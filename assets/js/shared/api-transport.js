/* Low-level fetch/JSONP execution for the shared API-client facade. */
(() => {
  "use strict";

  const modules = window.P2K_API_MODULES || (window.P2K_API_MODULES = {});
  if (modules.transport?.create) return;

  modules.transport = Object.freeze({
    create(dependencies) {
      const {
        nativeFetch, defaultTimeoutMs, jsonpEnabled, counters, integer,
        normalizeUrl, apiError, abortError, timeoutError, normalizeError,
        isCancelled, categoryForStatus, oauthSessionActive,
        executeOAuthGateway, waitForRealOAuthDecision, oauthBearerMode, retryAfterDeadline
      } = dependencies;

      function combineSignal(externalSignal, timeoutMs, url) {
        const controller = new AbortController();
        let timeoutTriggered = false;
        const timer = window.setTimeout(() => {
          timeoutTriggered = true;
          controller.abort();
        }, timeoutMs);
        const onAbort = () => controller.abort();
        externalSignal?.addEventListener("abort", onAbort, { once: true });
        return {
          signal: controller.signal,
          error() { return timeoutTriggered ? timeoutError(url) : abortError(url); },
          cleanup() {
            window.clearTimeout(timer);
            externalSignal?.removeEventListener("abort", onAbort);
          }
        };
      }

      function appendCallbackParameter(url, callbackName) {
        return `${url}${url.includes("?") ? "&" : "?"}callback=${encodeURIComponent(callbackName)}`;
      }

      function loadJSONP(url, { signal = null, timeoutMs = defaultTimeoutMs } = {}) {
        const normalizedUrl = normalizeUrl(url);
        if (!jsonpEnabled) {
          return Promise.reject(apiError("JSONP fallback is disabled.", {
            category: "network", code: "JSONP_DISABLED", url: normalizedUrl, retryable: true
          }));
        }
        counters.jsonp += 1;
        return new Promise((resolve, reject) => {
          if (signal?.aborted) { reject(abortError(normalizedUrl)); return; }
          const callbackName = `p2kApiJsonp_${Date.now()}_${Math.random().toString(36).slice(2)}`;
          const script = document.createElement("script");
          let timer = null;
          let settled = false;
          const cleanup = () => {
            if (timer !== null) window.clearTimeout(timer);
            signal?.removeEventListener("abort", onAbort);
            script.remove();
            try { delete window[callbackName]; }
            catch (_) { window[callbackName] = undefined; }
          };
          const finish = (handler, value) => {
            if (settled) return;
            settled = true;
            cleanup();
            handler(value);
          };
          const onAbort = () => finish(reject, abortError(normalizedUrl));
          window[callbackName] = data => finish(resolve, data);
          script.onerror = () => finish(reject, apiError(`JSONP request failed for ${normalizedUrl}`, {
            category: "network", code: "JSONP_FAILED", url: normalizedUrl, retryable: true
          }));
          timer = window.setTimeout(() => finish(reject, timeoutError(normalizedUrl)), timeoutMs);
          signal?.addEventListener("abort", onAbort, { once: true });
          script.src = appendCallbackParameter(normalizedUrl, callbackName);
          script.async = true;
          document.head.appendChild(script);
        });
      }

      function responseHeaders(response) {
        const headers = {};
        response.headers?.forEach?.((value, name) => { headers[name] = value; });
        if (!headers["content-type"]) headers["content-type"] = "application/json";
        return headers;
      }

      async function executeFetch(url, { headers, signal, timeoutMs, conditional = false, priority = 0, trafficClass = "foreground", route = {}, deferMode = "wait", forcePayload = false, freshMatch = false }) {
        await waitForRealOAuthDecision();
        // Once a logical request selects verified OAuth, keep its route for
        // conditional fetches and all subsequent attempts, even on expiry.
        if (oauthSessionActive() || oauthBearerMode?.() || (typeof document !== "undefined" && document.querySelector?.('meta[name="p2k-oauth-required"][content="1"]'))) route.bearer = true;
        counters.fetches += 1;
        if (conditional) counters.conditionalFetches += 1;
        if (route.bearer) {
          if (!oauthSessionActive()) throw apiError("Verified OAuth session is no longer available.", {
            category:"forbidden", code:"OAUTH_SESSION_NOT_READY", status:401, url, transport:"oauth-bearer", retryable:false
          });
          try { return await executeOAuthGateway(url, { headers, signal, priority, trafficClass, timeoutMs, deferMode, freshMatch }); }
          catch (error) { throw normalizeError(error, url, signal); }
        }
        const combined = combineSignal(signal, timeoutMs, url);
        try {
          return await nativeFetch(url, {
            method: "GET", mode: "cors", cache: forcePayload ? "no-store" : "no-cache", credentials: "omit",
            referrerPolicy: "no-referrer", headers, signal: combined.signal
          });
        } catch (error) {
          if (combined.signal.aborted) throw combined.error();
          throw normalizeError(error, url, signal);
        } finally {
          combined.cleanup();
        }
      }

      // HTTP response age is not a match modification timestamp.
      function matchSourceCheck(response, bearer) {
        const h=response.headers;
        const checkedAt=bearer ? Number(h.get("x-p2k-upstream-checked-at-ms"))||0 : Date.now();
        const rawAge=h.get("age");
        const age=rawAge!==null&&/^[0-9]{1,10}$/.test(rawAge)?Number(rawAge):null;
        const date=h.get("date"), dateMs=Date.parse(date||"");
        const dateLag=checkedAt>0&&Number.isFinite(dateMs)&&dateMs<=checkedAt+5000?Math.max(0,Math.ceil((checkedAt-dateMs)/1000)):null;
        const futureDate=checkedAt>0&&Number.isFinite(dateMs)&&dateMs>checkedAt+5000;
        const effectiveAge=age===null?dateLag:dateLag===null?age:Math.max(age,dateLag);
        const freshness=effectiveAge!==null&&effectiveAge>60?"aged":age!==null&&checkedAt>0&&!futureDate?"recent":"unknown";
        return {route:bearer?"OAuth":"public API",status:response.status,age:rawAge,date,
          checkedAt:checkedAt||null,effectiveAge,freshness,
          etag:h.get("etag"),lastModified:h.get("last-modified")};
      }

      async function fetchSnapshot(url, cachedEntry, options) {
        const signal = options.signal || null;
        const route = options.acquisitionRoute || {};
        const timeoutMs = integer(options.timeoutMs, defaultTimeoutMs, 1_000, 120_000);
        const baseHeaders = new Headers(options.headers || { Accept: "application/json" });
        const freshMatch = options.freshMatch === true && /^https:\/\/api\.chess\.com\/pub\/match\/\d+\/?$/.test(url);
        // Validators are valuable only when we have a readable cached body.
        // Explicit revalidation may still fall back to a normal full GET.
        if (freshMatch) {
          try {
            const cached=JSON.parse(cachedEntry?.body||"null");
            if (!cached || typeof cached!=="object" || !cached.teams) cachedEntry=null;
          } catch (_) { cachedEntry=null; }
          baseHeaders.delete("If-None-Match");
          baseHeaders.delete("If-Modified-Since");
        }
        const forcePayload = options.forcePayload === true;
        if (forcePayload) {
          baseHeaders.delete("If-None-Match");
          baseHeaders.delete("If-Modified-Since");
        }
        const conditionalHeaders = new Headers(baseHeaders);
        const hasConditional = !forcePayload && !(freshMatch&&route.skipConditional) && Boolean(cachedEntry?.etag || cachedEntry?.lastModified);
        if (hasConditional && cachedEntry?.etag) conditionalHeaders.set("If-None-Match", cachedEntry.etag);
        if (hasConditional && cachedEntry?.lastModified) conditionalHeaders.set("If-Modified-Since", cachedEntry.lastModified);

        let response;
        try {
          response = await executeFetch(url, {
            headers: hasConditional ? conditionalHeaders : baseHeaders, signal, timeoutMs,
            conditional: hasConditional, forcePayload, freshMatch, priority: Number(options.priority) || 0, route, deferMode: options.deferMode,
            trafficClass: options.trafficClass === "background" ? "background" : "foreground"
          });
        } catch (conditionalError) {
          if (freshMatch) {
            // A public CORS conditional failure can be retried as a plain GET,
            // within the same two-attempt budget (never another gateway route).
            if (!route.bearer && hasConditional && !isCancelled(conditionalError,signal)) route.skipConditional=true;
            throw conditionalError;
          }
          if (route.bearer || isCancelled(conditionalError, signal)) throw conditionalError;
          if (hasConditional) {
            counters.plainFetchRetries += 1;
            try {
              response = await executeFetch(url, {
                headers: baseHeaders, signal, timeoutMs, conditional: false, route, deferMode: options.deferMode,
                priority: Number(options.priority) || 0,
                trafficClass: options.trafficClass === "background" ? "background" : "foreground"
              });
            } catch (plainError) {
              if (route.bearer || isCancelled(plainError, signal)) throw plainError;
              if (options.jsonpFallback === false || !jsonpEnabled) throw plainError;
              const data = await loadJSONP(url, { signal, timeoutMs });
              return {url, body:JSON.stringify(data), status:200, statusText:"OK", headers:{"content-type":"application/json"}, etag:"", lastModified:"", fetchedAt:Date.now(), transport:"jsonp"};
            }
          } else {
            if (options.jsonpFallback === false || !jsonpEnabled) throw conditionalError;
            const data = await loadJSONP(url, { signal, timeoutMs });
            return {url, body:JSON.stringify(data), status:200, statusText:"OK", headers:{"content-type":"application/json"}, etag:"", lastModified:"", fetchedAt:Date.now(), transport:"jsonp"};
          }
        }

        // The acknowledgement also applies to 304, not just payload responses.
        if (freshMatch && route.bearer && (response.ok || response.status===304) && response.headers.get("x-p2k-fresh-match") !== "1") {
          throw apiError("OAuth gateway did not acknowledge the match revalidation.", {
            category:"server", code:"FRESH_MATCH_NOT_ACKNOWLEDGED", status:response.status, url, retryable:true
          });
        }
        const sourceCheck=freshMatch ? matchSourceCheck(response, Boolean(route.bearer)) : null;
        if (response.status === 304 && cachedEntry && hasConditional) {
          if (!freshMatch) return { ...cachedEntry, fetchedAt: Date.now(), transport: "conditional-cache" };
          // The exact body used to send the validators is the one revalidated.
          sourceCheck.etag=sourceCheck.etag||cachedEntry.etag||null;
          sourceCheck.lastModified=sourceCheck.lastModified||cachedEntry.lastModified||null;
          return { ...cachedEntry, fetchedAt: Date.now(), transport:"conditional-cache", sourceCheck,
            etag:response.headers.get("etag")||cachedEntry.etag,
            lastModified:response.headers.get("last-modified")||cachedEntry.lastModified };
        }
        if (!response.ok) {
          const status = Number(response.status) || 0;
          const category = categoryForStatus(status);
          const notBeforeMs = retryAfterDeadline(response.headers);
          throw apiError(`Unable to load ${url}: HTTP ${status}`, {
            ...category, status, url, transport: route.bearer ? "oauth-bearer" : "fetch", notBeforeMs,
            retryAfterMs: Math.max(0, notBeforeMs - Date.now())
          });
        }
        const body = await response.text();
        try { JSON.parse(body); }
        catch (cause) {
          throw apiError(`Unable to parse the response from ${url}`, {
            category: "parse", code: "RESPONSE_PARSE_ERROR", status: Number(response.status) || 200,
            url, retryable: false, cause
          });
        }
        return {
          url, body, status: Number(response.status) || 200, statusText: response.statusText || "OK",
          headers: responseHeaders(response), etag: response.headers.get("etag") || "",
          lastModified: response.headers.get("last-modified") || "",
          fetchedAt: Date.now(), transport: "fetch",
          ...(freshMatch ? {sourceCheck} : {})
        };
      }

      return Object.freeze({ executeFetch, fetchSnapshot });
    }
  });
})();
