/* Request/cache/retry coordination for the stable P2K API facade. */
(() => {
  "use strict";

  const modules = window.P2K_API_MODULES = window.P2K_API_MODULES || {};
  modules.requestCoordinator = Object.freeze({
    create(dependencies) {
      const {
        defaultAttempts, defaultTimeoutMs, retryBaseDelayMs, counters, integer,
        normalizeUrl, apiError, activityAwareOptions, normalizeError, isTransient,
        isCancelled, abortError, recordError, recordWarning, delay, jitter, waitUntil,
        endpointPriority, schedule, fetchSnapshot, cachedData, queueObservation,
        noteSuccess, noteTransientFailure
      } = dependencies;
      const backgroundRefreshes = new Map();

      function explicitRetryAllowed(error) {
        return error.retryable && ![401,403,429].includes(Number(error.status)) &&
          Math.max(Number(error.notBeforeMs||0)-Date.now(),Number(error.retryAfterMs||0))<=5000;
      }

      async function refresh(url, cachedEntry, options) {
        const cache = window.P2K_API_CACHE || null;
        const priority = Number.isFinite(Number(options.priority)) ? Number(options.priority) : endpointPriority(url);
        const task = async sharedSignal => {
          // A scoped observer measures actual coordinator acquisition tasks,
          // not cache probes, cache hits or coalesced waiters. A transport task
          // can contain more than one HTTP attempt; do not call this HTTP count.
          const notify=(phase,extra={})=>{
            try{options.acquisitionObserver?.({phase,url,background:options.trafficClass==="background",...extra});}catch(_){}
          };
          const snapshot = await schedule(
            async () => {
              notify("started");
              try{
                const result=await fetchSnapshot(url,cachedEntry,{...options,signal:sharedSignal||options.signal});
                notify(result.transport==="conditional-cache"?"unchanged":"payload");
                return result;
              }catch(error){
                notify(error?.deferred===true?"deferred":isCancelled(error,sharedSignal||options.signal)?"cancelled":"failed");
                throw error;
              }
            },
            { priority, signal: sharedSignal || options.signal, url }
          );
          const keep = !options.freshMatch || snapshot.sourceCheck?.freshness === "recent";
          if (keep && options.cacheMode !== "no-store" && cache?.put) await cache.put(snapshot);
          if (!keep) return snapshot;
          try {
            window.dispatchEvent(new CustomEvent("p2k-api-cache-updated", {
              detail: { url, fetchedAt: snapshot.fetchedAt, transport: snapshot.transport }
            }));
          } catch (_) { /* Older WebViews. */ }
          return snapshot;
        };
        // Explicit single-match analyses must not join an already running acquisition.
        if (cache?.coordinate && options.cacheMode !== "no-store" && !options.freshMatch) {
          const attempts = integer(options.attempts, defaultAttempts, 1, 6);
          const leaseMs = Math.max(90_000, (integer(options.timeoutMs, defaultTimeoutMs, 1_000, 120_000) * attempts) + 15_000);
          const snapshot = await cache.coordinate(url, task, { signal: options.signal, leaseMs });
          // An explicit full-payload request may have joined an ordinary
          // conditional request. Only in that case, acquire the representation
          // instead of treating its 304 as the requested full refresh.
          if (options.forcePayload === true && snapshot.transport === "conditional-cache") return task(options.signal);
          return snapshot;
        }
        return task(options.signal);
      }

      async function jsonOnce(url, options = {}) {
        const normalizedUrl = normalizeUrl(url);
        counters.requests += 1;
        const cache = window.P2K_API_CACHE || null;
        const requestedMode = String(options.cacheMode || (options.networkOnly ? "network-only" : "default")).toLowerCase();
        let cachedEntry = null;
        if (requestedMode !== "no-store") {
          cachedEntry = options.cacheProbe && typeof options.cacheProbe === "object"
            ? options.cacheProbe.entry
            : await cache?.get?.(normalizedUrl);
        }
        const policy = cache?.policyFor?.(normalizedUrl, cachedEntry) || {
          freshFor: 0, usableFor: 0, staleIfErrorFor: 0, networkPreferred: false
        };
        let cacheMode = policy.networkPreferred && requestedMode === "default" ? "network-only" : requestedMode;
        if (cacheMode === "no-store") cachedEntry = null;
        let age = cachedEntry ? Date.now() - Number(cachedEntry.fetchedAt || 0) : Infinity;
        // Synchronized interactive analyses may reuse a fresh entry, but must
        // await a single foreground revalidation when it is old. Do not start
        // a stale-while-revalidate task and a second concurrent foreground task.
        if (cacheMode === "revalidate-stale") {
          cacheMode = !policy.networkPreferred && cachedEntry && age <= Math.min(policy.freshFor, policy.usableFor) ? "default" : "network-only";
        }

        if (cacheMode === "cache-only") {
          if (!cachedEntry || age > policy.usableFor) {
            throw apiError(`No cached response is available for ${normalizedUrl}`, {
              category: "cache", code: "CACHE_MISS", url: normalizedUrl, retryable: false
            });
          }
          counters.cacheHits += 1;
          return { data: await cachedData(cachedEntry, normalizedUrl), cacheState: "HIT", fetchedAt: cachedEntry.fetchedAt, transport: cachedEntry.transport || "cache" };
        }

        if (cacheMode === "default" && cachedEntry && age <= policy.usableFor) {
          if (age > policy.freshFor && !backgroundRefreshes.has(normalizedUrl) && (window.P2K_TAB_ACTIVITY?.isActive?.() ?? true)) {
            const promise = refresh(normalizedUrl, cachedEntry, {
              ...options, signal: null, priority: -100, trafficClass: "background", cacheMode: "network-only"
            }).then(async snapshot => {
              // The caller received stale-but-usable cache data, but the completed background
              // network validation is still valuable to the universal observation pipeline.
              try {
                const data = await cachedData(snapshot, normalizedUrl);
                queueObservation(normalizedUrl, data, {
                  ...options, cacheState: "REFRESH", transport: snapshot.transport || "fetch"
                });
              } catch (_) { /* Cache update remains valid even if opportunistic ingest cannot decode it. */ }
              return snapshot;
            }).catch(error => {
              if (error?.deferred === true) { counters.deferredRequests = (counters.deferredRequests || 0) + 1; return; }
              recordWarning("Background refresh failed.", { url: normalizedUrl, category: error?.category || "unknown" });
            }).finally(() => backgroundRefreshes.delete(normalizedUrl));
            backgroundRefreshes.set(normalizedUrl, promise);
          }
          if (age <= policy.freshFor) counters.cacheHits += 1;
          else counters.cacheStaleHits += 1;
          try {
            return {
              data: await cachedData(cachedEntry, normalizedUrl),
              cacheState: age <= policy.freshFor ? "HIT" : "STALE",
              fetchedAt: cachedEntry.fetchedAt,
              transport: cachedEntry.transport || "cache"
            };
          } catch (error) {
            if (error.code !== "CACHE_PARSE_ERROR") throw error;
            cachedEntry = null;
            age = Infinity;
          }
        }

        if (options.cacheProbe) {
          throw apiError("No usable cached response.", {category:"cache",code:"CACHE_MISS",url:normalizedUrl});
        }

        counters.cacheMisses += 1;
        try {
          const snapshot = await refresh(normalizedUrl, cachedEntry, { ...options, cacheMode });
          noteSuccess();
          return {
            data: await cachedData(snapshot, normalizedUrl),
            cacheState: cachedEntry ? "REFRESH" : "MISS",
            fetchedAt: snapshot.fetchedAt,
            transport: snapshot.transport || "fetch",
            ...(options.freshMatch ? {sourceCheck:snapshot.sourceCheck} : {})
          };
        } catch (error) {
          const normalized = normalizeError(error, normalizedUrl, options.signal);
          // A deferred request never reached Chess.com. It is not a failure,
          // and stale-if-error must not turn it into a completed verification.
          if (normalized.deferred === true) throw normalized;
          if (isTransient(normalized)) noteTransientFailure(normalized);
          const analyzer404=options.allowMatch404Fallback===true && Number(normalized.status)===404 && /^https:\/\/api\.chess\.com\/pub\/match\/\d+\/?$/.test(normalizedUrl);
          // A cached body must not silently prevent the outer retry loop.
          const fallbackNow = !options.freshMatch || options.finalAttempt || !explicitRetryAllowed(normalized);
          if (fallbackNow && !isCancelled(normalized,options.signal) && cachedEntry && (isTransient(normalized)||analyzer404) && age <= Number(policy.staleIfErrorFor || policy.usableFor || 0)) {
            counters.staleIfErrorFallbacks += 1;
            const warning = {
              url: normalizedUrl, category: normalized.category, code:normalized.code,
              status:normalized.status, transport:normalized.transport,
              fetchedAt: cachedEntry.fetchedAt, ageMs: age
            };
            recordWarning("Using cached data because the network refresh failed.", warning);
            try {
              window.dispatchEvent(new CustomEvent("p2k-api-stale-fallback", { detail: warning }));
            } catch (_) { /* Older WebViews. */ }
            return {
              data: await cachedData(cachedEntry, normalizedUrl),
              cacheState: "STALE_IF_ERROR", fetchedAt: cachedEntry.fetchedAt, transport: cachedEntry.transport || "cache", warning,
              ...(options.freshMatch ? {sourceCheck:cachedEntry.sourceCheck} : {})
            };
          }
          throw normalized;
        }
      }

      async function jsonDetailed(url, options = {}) {
        const normalizedUrl = normalizeUrl(url);
        const activity = activityAwareOptions(options);
        options = { ...activity.options, acquisitionRoute: {} };
        // Scope the fresh policy to canonical single-match detail URLs only.
        options.freshMatch = options.freshMatch === true && /^https:\/\/api\.chess\.com\/pub\/match\/\d+\/?$/.test(normalizedUrl);
        if (options.freshMatch) Object.assign(options, {cacheMode:"network-only", forcePayload:false, jsonpFallback:false, cacheProbe:null, deferMode:"return", trafficClass:"foreground"});
        const signal = options.signal || null;
        const attempts = Math.min(options.freshMatch?2:6,integer(options.attempts, defaultAttempts, 1, 6));
        let lastError = null;
        let deferrals = 0;
        try {
          for (let attempt = 1; attempt <= attempts; attempt += 1) {
            try {
              const result = await jsonOnce(normalizedUrl, {...options,finalAttempt:attempt>=attempts});
              result.observationSource = options.observationSource;
              if (result.cacheState !== "STALE_IF_ERROR") {
                result.observationClaimToken = options.observationClaimToken;
                result.observationClaimKind = options.observationClaimKind;
              }
              if (!options.freshMatch || (result.cacheState!=="STALE_IF_ERROR"&&result.sourceCheck?.freshness==="recent")) queueObservation(normalizedUrl, result.data, result);
              return Object.freeze({ ...result, url: normalizedUrl, attempts: attempt, deferrals });
            } catch (error) {
              const normalized = normalizeError(error, normalizedUrl, signal);
              normalized.attempt = attempt;
              if (isCancelled(normalized, signal)) {
                counters.cancellations += 1;
                throw abortError(normalizedUrl);
              }
              if (options.cacheProbe && normalized.code === "CACHE_MISS") throw normalized;
              if (normalized.deferred === true) {
                deferrals++;
                counters.deferredRequests = (counters.deferredRequests || 0) + 1;
                const deadline = Math.max(Date.now() + 1, normalized.notBeforeMs || Date.now() + Math.max(1000, normalized.retryAfterMs || 0));
                try { window.dispatchEvent(new CustomEvent("p2k-api-deferred", { detail: { url:normalizedUrl, notBeforeMs:deadline, deferrals } })); } catch (_) {}
                if (options.deferMode === "return") { normalized.notBeforeMs = deadline; throw normalized; }
                try { await waitUntil(deadline, signal); }
                catch (cancelled) { if (isCancelled(cancelled, signal)) counters.cancellations++; throw cancelled; }
                attempt--; // No upstream attempt was spent. Keep the candidate pending.
                continue;
              }
              lastError = normalized;
              recordError(normalized);
              if (!normalized.retryable || attempt >= attempts || (options.freshMatch&&!explicitRetryAllowed(normalized))) break;
              counters.retries += 1;
              const floor = normalized.notBeforeMs || Date.now() + (normalized.retryAfterMs || 0);
              // Jitter applies to our own backoff, never the upstream minimum.
              const deadline = Math.max(floor, Date.now() + jitter(retryBaseDelayMs * attempt));
              try { await waitUntil(deadline, signal); }
              catch (cancelled) { if (isCancelled(cancelled, signal)) counters.cancellations++; throw cancelled; }
            }
          }
          throw lastError || apiError(`Unable to load ${normalizedUrl}`, { url: normalizedUrl });
        } finally {
          activity.cleanup();
        }
      }

      async function json(url, options = {}) { return (await jsonDetailed(url, options)).data; }
      return Object.freeze({ json, jsonDetailed });
    }
  });
})();
