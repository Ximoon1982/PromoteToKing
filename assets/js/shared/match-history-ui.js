/* Shared tracked-match history chart with clickable archive-change details. */
(() => {
  "use strict";

  const HOME_CONFIG = window.P2K_MATCH_HISTORY_HOME || {clubSlug:"promote-to-king",clubName:"Promote to King",shortName:"P2K"};
  const HOME_SLUG = String(HOME_CONFIG.clubSlug || "promote-to-king").toLowerCase();
  const HOME_NAME = String(HOME_CONFIG.clubName || "Promote to King");
  const HOME_SHORT = String(HOME_CONFIG.shortName || "P2K");
  const HOME_COLOR = "#91e09a";
  const OPPONENT_COLOR = "#ff8b79";
  const PROBABILITY_COLOR = "#9fd8ff";
  const MINIMUM_COLOR = "#ffd078";
  const hostsInFlight = new WeakSet();
  const rootContexts = new WeakMap();
  const pendingRefreshes = new WeakMap();
  const detailsPanels = new WeakMap();
  let openDetailsPanel = null;
  let detailsPanelSequence = 0;

  function escapeHTML(value) {
    return String(value ?? "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;")
      .replace(/'/g, "&#039;");
  }

  function escapeAttribute(value) {
    return escapeHTML(value).replace(/`/g, "&#096;");
  }

  function matchId(value) {
    const match = String(value || "").match(/(\d+)(?:\/?(?:[?#].*)?)?$/);
    return match ? match[1] : "";
  }

  function placeholderHTML(reference) {
    const id = matchId(reference);
    if (!id) return "";
    return `<div class="p2k-match-history" data-p2k-match-history="${escapeAttribute(id)}" hidden></div>`;
  }

  function formatTimestamp(value, compact = false) {
    let raw=String(value||"").trim();
    if(/^\d{4}-\d\d-\d\d[ T]\d\d:\d\d(?::\d\d(?:\.\d+)?)?$/.test(raw))raw=raw.replace(" ","T")+"Z";
    const date=new Date(raw);
    if(!Number.isFinite(date.getTime()))return String(value||"");
    return new Intl.DateTimeFormat("en-GB",compact
      ? {day:"2-digit",month:"short",hour:"2-digit",minute:"2-digit",hour12:false,timeZoneName:"short"}
      : {year:"numeric",month:"short",day:"2-digit",hour:"2-digit",minute:"2-digit",second:"2-digit",hour12:false,timeZoneName:"short"}
    ).format(date);
  }

  function clamp(value, minimum, maximum) {
    return Math.max(minimum, Math.min(maximum, value));
  }

  function normalizeTeams(match) {
    const raw = match?.teams;
    const rows = Array.isArray(raw) ? raw : raw && typeof raw === "object" ? Object.values(raw) : [];
    return rows.filter(team => team && typeof team === "object").map((team, index) => ({
      index,
      name: String(team.name || team.team_name || team.club_name || `Team ${index + 1}`),
      identity: String(team["@id"] || team.url || team.id || team.name || `team-${index}`),
      players: Array.isArray(team.players) ? team.players : []
    }));
  }

  function preferredTeams(teams) {
    return [...teams].sort((left, right) => {
      const isHome = team => {
        const identity=String(team.identity || "").toLowerCase();
        const slug=String(team.name || "").toLowerCase().replace(/[^a-z0-9]+/g,"-").replace(/^-|-$/g,"");
        return identity.endsWith("/club/"+HOME_SLUG) || identity.endsWith("/club/"+HOME_SLUG+"/") || slug===HOME_SLUG;
      };
      const leftHome=window.P2K_MATCH_HISTORY_HOME ? isHome(left) : /promote[- ]to[- ]king/i.test(`${left.identity} ${left.name}`);
      const rightHome=window.P2K_MATCH_HISTORY_HOME ? isHome(right) : /promote[- ]to[- ]king/i.test(`${right.identity} ${right.name}`);
      return Number(rightHome) - Number(leftHome) || left.index - right.index;
    });
  }

  function buildTeamDefinitions(snapshots) {
    const first = preferredTeams(normalizeTeams(snapshots[0]?.match));
    const definitions = first.slice(0, 2).map((team, index) => ({
      identity: team.identity,
      fallbackIndex: team.index,
      name: team.name,
      key: index === 0 ? "p2kCount" : "opponentCount"
    }));
    while (definitions.length < 2) {
      const index = definitions.length;
      definitions.push({ identity: `team-${index}`, fallbackIndex: index, name: index === 0 ? HOME_NAME : "Opponent", key: index === 0 ? "p2kCount" : "opponentCount" });
    }
    return definitions;
  }

  function resolveTeams(match, definitions) {
    const teams = normalizeTeams(match);
    return definitions.map(definition => teams.find(team => team.identity === definition.identity)
      || teams[definition.fallbackIndex]
      || { name: definition.name, identity: definition.identity, players: [] });
  }

  function lineupFingerprint(teams) {
    return teams.map(team => (Array.isArray(team?.players) ? team.players : [])
      .map(player => `${playerIdentity(player)}:${playerRating(player) ?? ""}`)
      .filter(value => !value.startsWith(":"))
      .sort()
      .join("|")).join("||");
  }

  function omitUnchangedLineups(points) {
    if (!Array.isArray(points) || points.length <= 2) return Array.isArray(points) ? points.slice() : [];
    const kept = [];
    let start = 0;
    const fingerprintAt = index => lineupFingerprint(points[index]?.teams);
    for (let index = 1; index <= points.length; index += 1) {
      const sameRun = index < points.length && fingerprintAt(index) === fingerprintAt(start) && points[index]?.isLive !== true && points[index].p2kWinProbability === points[start].p2kWinProbability && points[index].minPlayers === points[start].minPlayers;
      if (sameRun) continue;
      kept.push(points[start]);
      const last = index - 1;
      if (last > start) kept.push(points[last]);
      start = index;
    }
    return kept.filter((point, index, all) => index === 0 || point !== all[index - 1]);
  }

  function archiveTimestamp(value) {
    let raw = String(value || "").trim();
    if (/^\d{4}-\d\d-\d\d[ T]\d\d:\d\d(?::\d\d(?:\.\d+)?)?$/.test(raw)) raw = raw.replace(" ", "T") + "Z";
    return Date.parse(raw);
  }

  function pointTimestamp(point, fallback = 0) {
    const value = archiveTimestamp(point?.trackedAt);
    return Number.isFinite(value) ? value : fallback;
  }

  function axisTimestamp(value, span) {
    const date = new Date(value);
    if (!Number.isFinite(date.getTime())) return "";
    const options = span > 7 * 86400000
      ? { day: "2-digit", month: "short" }
      : { day: "2-digit", month: "short", hour: "2-digit", minute: "2-digit", hour12: false };
    return new Intl.DateTimeFormat("en-GB", { ...options }).format(date);
  }

  function linePath(rows, xFor, yFor, key) {
    let move = true;
    return rows.map((row, index) => {
      if (row.point[key] == null || !Number.isFinite(Number(row.point[key]))) { move = true; return ""; }
      const command = move ? "M" : "L"; move = false;
      return `${command}${xFor(row.point, index).toFixed(2)},${yFor(row.point[key]).toFixed(2)}`;
    }).join(" ");
  }

  function chartHTML(allPoints, options = {}) {
    if (!Array.isArray(allPoints) || allPoints.length === 0) return "";
    const large = options.large === true;
    const rangeStart = clamp(Number(options.start ?? 0), 0, allPoints.length - 1);
    const rangeEnd = clamp(Number(options.end ?? (allPoints.length - 1)), rangeStart, allPoints.length - 1);
    const fullHistory = options.fullHistory || allPoints;
    const indexes = new Map(fullHistory.map((point,index)=>[point,index]));
    const rows = allPoints.slice(rangeStart, rangeEnd + 1).map(point => ({ point, sourceIndex: indexes.get(point) }));
    const matchStart = Number.isFinite(options.matchStart) ? options.matchStart : null;
    const points = rows.map(row => row.point);
    const homeName = String(allPoints.at(-1).teams[0]?.name || allPoints.at(-1).p2kName || HOME_NAME);
    const opponentName = String(allPoints.at(-1).teams[1]?.name || allPoints.at(-1).opponentName || "Opponent");
    const probabilityName = homeName === HOME_NAME ? HOME_SHORT : homeName;
    const width = large ? 1120 : 760;
    const height = large ? 470 : 350;
    const left = large ? 64 : 52;
    const right = large ? 64 : 54;
    const top = large ? 26 : 20;
    const bottom = large ? 82 : 68;
    const plotWidth = width - left - right;
    const plotHeight = height - top - bottom;
    const maxPlayers = Math.max(1, ...points.flatMap(point => [point.p2kCount, point.opponentCount, point.minPlayers || 0]));
    const step = Math.max(1, Math.ceil(maxPlayers / 5));
    const playerAxisMax = Math.max(step, Math.ceil(maxPlayers / step) * step);
    const rawTimes = rows.map((row, index) => pointTimestamp(row.point, index));
    let timeMin = Math.min(...rawTimes), timeMax = Math.max(...rawTimes);
    if (!Number.isFinite(timeMin) || !Number.isFinite(timeMax)) { timeMin = 0; timeMax = Math.max(1, rows.length - 1); }
    if (matchStart !== null && matchStart >= timeMax) timeMax = matchStart;
    if (timeMax <= timeMin) timeMax = timeMin + 1;
    const timeSpan = timeMax - timeMin;
    const xFor = (point, localIndex) => {
      const time = pointTimestamp(point, timeMin + localIndex);
      return left + ((time - timeMin) / timeSpan) * plotWidth;
    };
    const yPlayers = value => top + plotHeight - (clamp(Number(value) || 0, 0, playerAxisMax) / playerAxisMax) * plotHeight;
    const yProbability = value => top + plotHeight - clamp(Number(value) || 0, 0, 1) * plotHeight;

    let grid = "";
    for (let value = 0; value <= playerAxisMax; value += step) {
      const y = yPlayers(value);
      grid += `<line x1="${left}" y1="${y.toFixed(2)}" x2="${width - right}" y2="${y.toFixed(2)}" stroke="rgba(255,255,255,.08)" stroke-width="1" />`;
      grid += `<text x="${left - 7}" y="${(y + 4).toFixed(2)}" text-anchor="end" fill="#bfb7ae" font-size="${large ? 12 : 10}">${value}</text>`;
    }
    [0, 25, 50, 75, 100].forEach(value => {
      const y = yProbability(value / 100);
      grid += `<text x="${width - right + 7}" y="${(y + 4).toFixed(2)}" text-anchor="start" fill="#9fcfe7" font-size="${large ? 12 : 10}">${value}%</text>`;
    });
    const tickCount = Math.min(6, Math.max(2, rows.length));
    for (let index = 0; index < tickCount; index += 1) {
      const time = timeMin + timeSpan * index / Math.max(1, tickCount - 1);
      const x = left + plotWidth * index / Math.max(1, tickCount - 1);
      grid += `<line x1="${x.toFixed(2)}" y1="${top}" x2="${x.toFixed(2)}" y2="${top + plotHeight}" stroke="rgba(255,255,255,.035)" stroke-width="1" />`;
      grid += `<text x="${x.toFixed(2)}" y="${height - 33}" text-anchor="${index === 0 ? "start" : index === tickCount - 1 ? "end" : "middle"}" fill="#aaa198" font-size="${large ? 11 : 9}">${escapeHTML(axisTimestamp(time, timeSpan))}</text>`;
    }

    const homePath = linePath(rows, xFor, yPlayers, "p2kCount");
    const opponentPath = linePath(rows, xFor, yPlayers, "opponentCount");
    const probabilityPath = linePath(rows, xFor, yProbability, "p2kWinProbability");
    const minimumValues = points.map(point => Number(point.minPlayers) || 0);
    const minimumIsStable = minimumValues.every(value => value === minimumValues[0]);
    const minimumPath = minimumIsStable
      ? `<line x1="${left}" y1="${yPlayers(minimumValues[0]).toFixed(2)}" x2="${width - right}" y2="${yPlayers(minimumValues[0]).toFixed(2)}" stroke="${MINIMUM_COLOR}" stroke-width="1.2" stroke-dasharray="7 5" />`
      : `<path d="${linePath(rows, xFor, yPlayers, "minPlayers")}" fill="none" stroke="${MINIMUM_COLOR}" stroke-width="1.2" stroke-dasharray="7 5" />`;

    const startX = matchStart !== null && matchStart >= timeMin && matchStart <= timeMax ? left + (matchStart-timeMin)/timeSpan*plotWidth : null;
    const startMarker = startX === null ? "" : `<g><line x1="${startX}" y1="${top}" x2="${startX}" y2="${top+plotHeight}" stroke="#ffd078" stroke-width="2" stroke-dasharray="3 4" data-p2k-history-match-start="1"/><text x="${Math.max(left+4,startX-5)}" y="${top+12}" fill="#ffd078" text-anchor="${startX-left<80?"start":"end"}" font-size="10">Match start</text><title>Reported start: ${escapeHTML(formatTimestamp(new Date(matchStart).toISOString()))}</title></g>`;
    const pointGroups = rows.map((row, localIndex) => {
      const point = row.point;
      const x = xFor(point, localIndex);
      const previousX = localIndex === 0 ? left : (xFor(rows[localIndex - 1].point, localIndex - 1) + x) / 2;
      const nextX = localIndex === rows.length - 1 ? (startX !== null ? Math.min(width-right,x+Math.max(4,Math.min(25,(startX-x)/2))) : width - right) : (x + xFor(rows[localIndex + 1].point, localIndex + 1)) / 2;
      const tooltip = [
        point.isLive ? "Latest verified API lineup" : formatTimestamp(point.trackedAt),
        `${homeName}: ${point.p2kCount} registered`,
        `${opponentName}: ${point.opponentCount} registered`,
        `Minimum required: ${point.minPlayers || 0}`,
        `${probabilityName} win probability: ${point.p2kWinProbability == null ? "Unavailable" : (point.p2kWinProbability * 100).toFixed(1)+"%"}`,
        "Click for lineup evolution"
      ].join(" | ");
      return `<g>
        <circle cx="${x.toFixed(2)}" cy="${yPlayers(point.p2kCount).toFixed(2)}" r="${point.isLive ? 4.6 : 3.5}" fill="${HOME_COLOR}" stroke="${point.isLive ? "#fff" : "#171513"}" stroke-width="1.2" />
        <circle cx="${x.toFixed(2)}" cy="${yPlayers(point.opponentCount).toFixed(2)}" r="${point.isLive ? 4.6 : 3.5}" fill="${OPPONENT_COLOR}" stroke="${point.isLive ? "#fff" : "#171513"}" stroke-width="1.2" />
        ${point.p2kWinProbability == null ? "" : `<circle cx="${x.toFixed(2)}" cy="${yProbability(point.p2kWinProbability).toFixed(2)}" r="${point.isLive ? 4.2 : 3}" fill="${PROBABILITY_COLOR}" stroke="${point.isLive ? "#fff" : "#171513"}" stroke-width="1.2" />`}
        <rect class="p2k-history-hit" data-p2k-history-index="${row.sourceIndex}" x="${previousX.toFixed(2)}" y="${top}" width="${Math.max(1, nextX - previousX).toFixed(2)}" height="${plotHeight}" fill="transparent" tabindex="0" role="button" aria-label="${escapeAttribute(point.isLive ? "Latest verified API lineup" : formatTimestamp(point.trackedAt))}. Open lineup evolution."><title>${escapeAttribute(tooltip)}</title></rect>
      </g>`;
    }).join("");

    const heading = large ? "" : `<div class="p2k-chart-heading"><div class="p2k-chart-title">Lineup evolution and win-probability history<button type="button" class="p2k-info-mark p2k-info-button" aria-expanded="false" aria-controls="p2kSharedInfoPopover" aria-label="Recruitment tracking graph information" data-p2k-info-message="Stored registration snapshots are plotted on a real time axis. Once a match starts, only pre-start registration data is shown. The blue line is the historical rating-based win probability.">i</button></div><div class="p2k-history-chart-actions"><button class="p2k-chart-expand p2k-history-expand" type="button" data-p2k-history-expand>View larger</button></div></div>`;
    return `${heading}
      <div class="p2k-chart-wrap p2k-history-chart-wrap">
        <div class="p2k-chart-scroll">
          <svg class="p2k-chart-svg p2k-history-chart" width="${width}" height="${height}" viewBox="0 0 ${width} ${height}" role="img" aria-label="Registration history for ${escapeAttribute(homeName)} and ${escapeAttribute(opponentName)}, minimum required players, and ${escapeAttribute(probabilityName)} win probability">
            ${grid}
            <line x1="${left}" y1="${top + plotHeight}" x2="${width - right}" y2="${top + plotHeight}" stroke="rgba(255,255,255,.22)" stroke-width="1" />
            ${minimumPath}
            <path d="${homePath}" fill="none" stroke="${HOME_COLOR}" stroke-width="2.4" stroke-linejoin="round" stroke-linecap="round" />
            <path d="${opponentPath}" fill="none" stroke="${OPPONENT_COLOR}" stroke-width="2.4" stroke-linejoin="round" stroke-linecap="round" />
            <path d="${probabilityPath}" fill="none" stroke="${PROBABILITY_COLOR}" stroke-width="2" stroke-dasharray="4 3" stroke-linejoin="round" stroke-linecap="round" />
            ${startMarker}
            ${pointGroups}
          </svg>
        </div>
        <div class="p2k-chart-legend">
          <span><i class="p2k-chart-swatch" style="background:${HOME_COLOR}"></i>${escapeHTML(homeName)} registrations</span>
          <span><i class="p2k-chart-swatch" style="background:${OPPONENT_COLOR}"></i>${escapeHTML(opponentName)} registrations</span>
          <span><i class="p2k-chart-swatch p2k-history-minimum-swatch"></i>Minimum required</span>
          <span><i class="p2k-chart-swatch p2k-history-probability-swatch"></i>${escapeHTML(probabilityName)} win probability</span>
          ${points.some(point=>point.isLive)?'<span><i class="p2k-chart-swatch p2k-history-live-swatch"></i>Latest verified API lineup</span>':''}
        </div>
        <div class="p2k-chart-note">Real UTC timescale · ${matchStart !== null?"registration history ends at reported match start":points.some(point=>point.isLive)?"final point is the latest verified API lineup":"archived observations only; no verified live point"} · hover for exact values · click a point for changes. <button type="button" class="p2k-history-details-nav" data-p2k-history-browse>Browse all recordings (${fullHistory.filter(p=>!p.isLive).length})</button></div>
        <div class="p2k-history-details-slot" aria-live="polite"></div>
      </div>`;
  }

  function playerIdentity(player) {
    return String(player?.username || player?.name || player?.user || "").trim().toLowerCase();
  }

  function playerRating(player) {
    const value = Number(player?.rating ?? player?.elo ?? player?.score);
    return Number.isFinite(value) && value > 0 ? Math.round(value) : null;
  }

  function timeoutRate(player) {
    for (const field of ["timeout_percent", "timeout_percentage", "timeout_rate", "timeout"]) {
      const value = Number(player?.[field]);
      if (!Number.isFinite(value) || value < 0) continue;
      return value;
    }
    return null;
  }

  function changedPlayers(currentPlayers, previousPlayers) {
    const current = new Map(currentPlayers.map(player => [playerIdentity(player), player]).filter(([identity]) => identity));
    const previous = new Map(previousPlayers.map(player => [playerIdentity(player), player]).filter(([identity]) => identity));
    return {
      added: [...current].filter(([identity]) => !previous.has(identity)).map(([, player]) => player),
      removed: [...previous].filter(([identity]) => !current.has(identity)).map(([, player]) => player),
      ratingChanged: [...current].filter(([identity, player]) => previous.has(identity) && playerRating(player) !== playerRating(previous.get(identity)))
        .map(([identity, player]) => ({ player, previous: previous.get(identity) }))
    };
  }

  function playerRows(changes) {
    const rows = [
      ...changes.added.map(player => ({ player, sign: "+", type: "added" })),
      ...changes.removed.map(player => ({ player, sign: "−", type: "removed" })),
      ...changes.ratingChanged.map(change => ({ ...change, sign: "↕", type: "rating" }))
    ];
    if (!rows.length) return '<tr><td class="p2k-history-empty" colspan="3">No lineup change</td></tr>';
    return rows.map(row => {
      const username = playerIdentity(row.player) || "unknown-player";
      const rating = playerRating(row.player);
      const previousRating = row.previous ? playerRating(row.previous) : null;
      const ratingText = row.type === "rating" ? `${previousRating ?? "—"} → ${rating ?? "—"}` : rating ?? "—";
      const timeout = timeoutRate(row.player);
      return `<tr class="p2k-history-player-${row.type}">
        <td><span class="p2k-history-sign">${row.sign}</span><a href="https://www.chess.com/member/${encodeURIComponent(username)}" target="_blank" rel="noopener noreferrer">${escapeHTML(username)}</a></td>
        <td>${ratingText}</td>
        <td>${timeout === null ? "—" : `${Math.round(timeout * 10) / 10}%`}</td>
      </tr>`;
    }).join("");
  }

  function teamPanel(team, previousTeam, baseline) {
    const changes = baseline ? { added: [], removed: [], ratingChanged: [] } : changedPlayers(team?.players || [], previousTeam?.players || []);
    const balance = changes.added.length - changes.removed.length;
    return `<section class="p2k-history-team-panel">
      <h3>${escapeHTML(team?.name || "Team")}</h3>
      ${baseline ? '<div class="p2k-history-baseline">Initial archive: no previous snapshot is available for comparison.</div>' : `<div class="p2k-history-table-wrap"><table class="p2k-history-change-table"><thead><tr><th>Player</th><th>Rating</th><th>Timeout</th></tr></thead><tbody>${playerRows(changes)}</tbody></table></div>`}
      <div class="p2k-history-totals">
        <div><strong>Added</strong><span>+${changes.added.length}</span></div>
        <div><strong>Removed</strong><span>−${changes.removed.length}</span></div>
        <div><strong>Balance</strong><span>${balance > 0 ? "+" : ""}${balance}</span></div>
      </div>
    </section>`;
  }

  function formatPlayerPlainText(player, sign) {
    const username = playerIdentity(player) || "unknown-player";
    const rating = playerRating(player);
    const timeout = timeoutRate(player);
    return `${sign} ${username} | Rating: ${rating ?? "—"} | Timeout: ${timeout === null ? "—" : `${Math.round(timeout * 10) / 10}%`}`;
  }

  function teamPlainText(team, previousTeam, baseline) {
    if (baseline) {
      return `${team?.name || "Team"}\nInitial archive: no previous snapshot is available for comparison.\nAdded: 0 | Removed: 0 | Balance: 0`;
    }
    const changes = changedPlayers(team?.players || [], previousTeam?.players || []);
    const rows = [
      ...changes.added.map(player => formatPlayerPlainText(player, "+")),
      ...changes.removed.map(player => formatPlayerPlainText(player, "−")),
      ...changes.ratingChanged.map(change => `↕ ${playerIdentity(change.player)} | Rating: ${playerRating(change.previous) ?? "—"} → ${playerRating(change.player) ?? "—"}`)
    ];
    const balance = changes.added.length - changes.removed.length;
    return [
      team?.name || "Team",
      ...(rows.length ? rows : ["No lineup change"]),
      `Added: ${changes.added.length} | Removed: ${changes.removed.length} | Rating changes: ${changes.ratingChanged.length} | Balance: ${balance > 0 ? "+" : ""}${balance}`
    ].join("\n");
  }

  function changesPlainText(point, previous, index, total) {
    return [
      "Lineup evolution",
      `${formatTimestamp(point.trackedAt)} | Recording ${index + 1} of ${total}`,
      "",
      ...point.teams.slice(0, 2).flatMap((team, teamIndex) => [
        teamPlainText(team, previous?.teams?.[teamIndex], index === 0),
        ""
      ])
    ].join("\n").trim();
  }

  function csvCell(value) {
    let text = value == null ? "" : String(value);
    // Spreadsheet formula protection for user-controlled text, even after leading whitespace.
    if (typeof value !== "number" && /^[\s\uFEFF]*[=+@-]|^[\t\r\n]/.test(text)) text = "'" + text;
    return '"' + text.replace(/"/g, '""') + '"';
  }

  function snapshotCSV(snapshot, id) {
    const rows = [["match_id","recorded_at_utc","team","team_identity","username","rating","timeout_percent","rd","status"]];
    const stamp = archiveTimestamp(snapshot.trackedAt);
    const recorded = Number.isFinite(stamp) ? new Date(stamp).toISOString() : snapshot.trackedAt;
    for (const team of normalizeTeams(snapshot.match)) {
      for (const player of team.players) {
        const numeric = (value, positive=false) => (typeof value === "number" || (typeof value === "string" && value.trim() !== "")) && Number.isFinite(Number(value)) && (positive ? Number(value)>0 : Number(value)>=0) ? Number(value) : "";
        const rating = numeric(player?.rating ?? player?.elo, true);
        let timeout = "";
        for (const field of ["timeout_percent","timeout_percentage","timeout_rate","timeout"]) {
          const value = numeric(player?.[field]);
          if (value !== "") { timeout = value; break; }
        }
        rows.push([id,recorded,team.name,team.identity,player?.username ?? player?.name ?? player?.user ?? "",rating,timeout,numeric(player?.rd),player?.status ?? ""]);
      }
    }
    return "\uFEFF" + rows.map(row=>row.map(csvCell).join(",")).join("\r\n") + "\r\n";
  }

  function downloadSnapshot(point, id, index, format) {
    if (!point?.archive || point.isLive) return;
    const stamp = archiveTimestamp(point.archive.trackedAt);
    const time = Number.isFinite(stamp) ? new Date(stamp).toISOString().replace(/[:.]/g,"-") : "unknown-time";
    const name = `P2K-match-${id || "archive"}-registration-${time}-${index+1}.${format}`;
    const content = format === "json" ? JSON.stringify(point.archive, null, 2)+"\n" : snapshotCSV(point.archive,id);
    const url = URL.createObjectURL(new Blob([content],{type:format==="json"?"application/json":"text/csv;charset=utf-8"}));
    const link = document.createElement("a");
    link.href=url; link.download=name; document.body.appendChild(link);
    try { link.click(); } finally { link.remove(); window.setTimeout(()=>URL.revokeObjectURL(url),1000); }
  }

  async function copyPlainText(text) {
    if (navigator.clipboard?.writeText && window.isSecureContext) {
      await navigator.clipboard.writeText(text);
      return;
    }
    const textarea = document.createElement("textarea");
    textarea.value = text;
    textarea.setAttribute("readonly", "");
    textarea.style.position = "fixed";
    textarea.style.left = "-9999px";
    document.body.appendChild(textarea);
    textarea.select();
    const copied = document.execCommand("copy");
    textarea.remove();
    if (!copied) throw new Error("Copy is unavailable.");
  }

  function closeDetails(panel = openDetailsPanel) {
    if (!panel) return;
    panel.hidden = true;
    const host = panel.closest(".p2k-match-history");
    host?.querySelectorAll("[data-p2k-history-index][aria-expanded='true']").forEach(target => target.setAttribute("aria-expanded", "false"));
    if (openDetailsPanel === panel) openDetailsPanel = null;
  }

  function ensureDetailsPanel(host) {
    let panel = detailsPanels.get(host);
    if (panel) return panel;
    const slot = host.querySelector(".p2k-history-details-slot") || host.appendChild(document.createElement("div"));
    slot.classList.add("p2k-history-details-slot");
    panel = document.createElement("div");
    panel.className = "p2k-history-details-backdrop";
    panel.hidden = true;
    const titleId = `p2kHistoryDetailsTitle${++detailsPanelSequence}`;
    panel.innerHTML = `<div class="p2k-history-details-dialog" role="dialog" aria-modal="false" aria-labelledby="${titleId}">
      <div class="p2k-history-details-header">
        <div><h2 id="${titleId}" class="p2k-history-details-title">Lineup evolution</h2><p class="p2k-history-details-subtitle"></p></div>
        <div class="p2k-history-details-actions">
          <button type="button" class="p2k-history-details-nav" data-p2k-history-previous title="Show the previous recording">Previous</button>
          <button type="button" class="p2k-history-details-nav" data-p2k-history-next title="Show the next recording">Next</button>
          <button type="button" class="p2k-history-details-copy" title="Copy the displayed changes as plain text">Copy text</button>
          <button type="button" class="p2k-history-details-nav" data-p2k-history-download="json">Download JSON</button>
          <button type="button" class="p2k-history-details-nav" data-p2k-history-download="csv">Download CSV</button>
          <button type="button" class="p2k-history-details-close">Close</button>
        </div>
      </div>
      <div class="p2k-history-details-columns"></div>
      <p class="p2k-history-details-note">Ratings and timeout rates are taken from the selected archived match sheet.</p>
    </div>`;
    slot.appendChild(panel);
    panel.querySelector(".p2k-history-details-close").addEventListener("click", () => closeDetails(panel));
    panel.querySelector("[data-p2k-history-previous]").addEventListener("click", () => {
      const points = panel._p2kPoints || [];
      openChanges(host, points, Math.max(0, Number(panel.dataset.index || 0) - 1), null);
    });
    panel.querySelector("[data-p2k-history-next]").addEventListener("click", () => {
      const points = panel._p2kPoints || [];
      openChanges(host, points, Math.min(points.length - 1, Number(panel.dataset.index || 0) + 1), null);
    });
    panel.querySelector(".p2k-history-details-copy").addEventListener("click", async event => {
      const button = event.currentTarget;
      const text = String(panel.dataset.plainText || "");
      if (!text) return;
      const original = button.textContent;
      try {
        await copyPlainText(text);
        button.textContent = "Copied";
        button.classList.add("p2k-history-copy-success");
      } catch (_) {
        button.textContent = "Copy failed";
        button.classList.add("p2k-history-copy-error");
      }
      window.setTimeout(() => {
        button.textContent = original;
        button.classList.remove("p2k-history-copy-success", "p2k-history-copy-error");
      }, 1700);
    });
    panel.querySelectorAll("[data-p2k-history-download]").forEach(button=>button.addEventListener("click",()=>{
      const index=Number(panel.dataset.index || 0);
      downloadSnapshot(panel._p2kPoints?.[index],panel._p2kMatchId,index,button.dataset.p2kHistoryDownload);
    }));
    detailsPanels.set(host, panel);
    return panel;
  }

  function openChanges(host, points, index, trigger) {
    const point = points[index];
    if (!point) return;
    const previous = index > 0 ? points[index - 1] : null;
    const panel = ensureDetailsPanel(host);
    if (openDetailsPanel && openDetailsPanel !== panel) closeDetails(openDetailsPanel);
    panel.querySelector(".p2k-history-details-title").textContent = "Lineup evolution";
    panel.querySelector(".p2k-history-details-subtitle").textContent = `${point.isLive ? "Latest verified API lineup" : formatTimestamp(point.trackedAt)} · Recording ${index + 1} of ${points.length}`;
    const probability = point.p2kWinProbability == null ? null : 100 * point.p2kWinProbability;
    const previousProbability = previous?.p2kWinProbability == null ? null : 100 * previous.p2kWinProbability;
    const delta = probability === null || previousProbability === null ? null : probability - previousProbability;
    const probabilityText = probability === null ? "Unavailable" : probability.toFixed(1)+"%";
    const probabilityName = point.teams[0]?.name === HOME_NAME ? HOME_SHORT : point.teams[0]?.name || HOME_SHORT;
    const winRate = `<section class="p2k-history-winrate"><span>Modeled ${escapeHTML(probabilityName)} win probability</span><strong>${probabilityText}</strong><small>${point.isLive ? "Latest verified API model" : "Archived model"}${delta === null ? " · baseline" : ` · ${delta >= 0 ? "+" : ""}${delta.toFixed(1)} percentage points vs previous timeslot`}</small></section>`;
    panel.querySelector(".p2k-history-details-columns").innerHTML = winRate + point.teams.slice(0, 2).map((team, teamIndex) => teamPanel(team, previous?.teams?.[teamIndex], index === 0)).join("");
    panel.dataset.plainText = `${changesPlainText(point, previous, index, points.length)}\n\nModeled ${probabilityName} win probability: ${probabilityText}${delta === null ? "" : ` (${delta >= 0 ? "+" : ""}${delta.toFixed(1)} pp vs previous)`}`;
    panel.dataset.index = String(index);
    panel._p2kPoints = points;
    panel._p2kMatchId = host._p2kMatchId || host.dataset.p2kMatchHistory || matchId(point.archive?.match?.["@id"] || point.archive?.match?.url);
    panel.querySelectorAll("[data-p2k-history-download]").forEach(button=>{button.disabled = !point.archive || point.isLive;});
    panel.querySelector(".p2k-history-details-note").textContent=point.isLive?"Latest verified API lineup (not an archived recording).":"Exports include both full archived team lineups; missing fields remain missing in JSON or empty in CSV.";
    panel.querySelector("[data-p2k-history-previous]").disabled = index <= 0;
    panel.querySelector("[data-p2k-history-next]").disabled = index >= points.length - 1;
    host.querySelectorAll("[data-p2k-history-index]").forEach(target => target.setAttribute("aria-expanded", "false"));
    trigger?.setAttribute("aria-expanded", "true");
    panel.hidden = false;
    openDetailsPanel = panel;
    requestAnimationFrame(() => {
      panel.querySelector(".p2k-history-details-close")?.focus({ preventScroll: true });
    });
  }


  function renderHistoryHost(host, points, { large = false, matchStart = null, id = "" } = {}) {
    const graphPoints = omitUnchangedLineups(points);
    if(id)host._p2kMatchId=id;
    host.innerHTML = chartHTML(graphPoints, { large, fullHistory:points, matchStart });
    bindPointActions(host, points, { large, matchStart, id });
  }

  function openLargerChart(host, points, trigger, options = {}) {
    const modal = window.P2K_UPCOMING_CHART_MODAL;
    if (!modal?.open || !Array.isArray(points) || !points.length) return;
    const homeName = String(points.at(-1)?.teams?.[0]?.name || points.at(-1)?.p2kName || HOME_NAME);
    const opponentName = String(points.at(-1)?.teams?.[1]?.name || points.at(-1)?.opponentName || "Opponent");
    modal.open({
      titleHTML: `Lineup evolution — ${escapeHTML(homeName)} vs ${escapeHTML(opponentName)}<button type="button" class="p2k-info-mark p2k-info-button" aria-expanded="false" aria-controls="p2kSharedInfoPopover" aria-label="Recruitment tracking graph information" data-p2k-info-message="The enlarged graph uses a real UTC timescale. After match start it shows the registration archive only. Select a timeslot to see changes and download the complete archived recording.">i</button>`,
      bodyHTML: `<div class="p2k-match-history p2k-history-large-host"></div>`,
      trigger,
      afterRender: body => {
        const largeHost = body.querySelector(".p2k-history-large-host");
        if (largeHost) renderHistoryHost(largeHost, points, { ...options, large: true });
      }
    });
  }

  function bindPointActions(host, points, options = {}) {
    host.querySelector("[data-p2k-history-expand]")?.addEventListener("click", event => openLargerChart(host, points, event.currentTarget, options));
    host.querySelector("[data-p2k-history-browse]")?.addEventListener("click",event=>openChanges(host,points,Math.max(0,points.length-1-Number(Boolean(points.at(-1)?.isLive))),event.currentTarget));
    host.querySelectorAll("[data-p2k-history-index]").forEach(target => {
      target.setAttribute("aria-expanded", "false");
      const open = () => openChanges(host, points, Number(target.dataset.p2kHistoryIndex), target);
      target.addEventListener("click", open);
      target.addEventListener("keydown", event => {
        if (event.key === "Enter" || event.key === " ") { event.preventDefault(); open(); }
      });
    });
  }

  // Context lifetime is one explicit match acquisition, never a global live cache.
  function createContext(id, result) {
    return {
      id: matchId(id),
      observedMatch: result?.data || null,
      liveMatch: ["MISS", "REFRESH"].includes(result?.cacheState) && (!result.sourceCheck || result.sourceCheck.freshness==="recent") ? result.data : null,
      observedAt: Number.isFinite(Number(result?.fetchedAt)) && Number(result.fetchedAt)>0 ? new Date(Number(result.fetchedAt)).toISOString() : "",
      archivePromise: null
    };
  }

  async function loadArchive(url, context) {
    if (context?.archivePromise) return context.archivePromise;
    const promise = (async () => {
      const response = await fetch(url.href, { cache: "no-store", credentials: "same-origin" });
      if (!response.ok) throw new Error("History unavailable");
      const payload = await response.json();
      if (!Array.isArray(payload?.snapshots)) throw new Error("Incomplete history response");
      return payload.snapshots;
    })();
    if (context) context.archivePromise = promise;
    try { return await promise; }
    catch (_) {
      if (context?.archivePromise === promise) context.archivePromise = null;
      return [];
    }
  }

  function registrationSheet(match) {
    const status = String(match?.status || "").toLowerCase().replace(/[-\s]+/g,"_");
    if (["registration","registered","registering","open"].includes(status)) return true;
    // Legacy sheets without status are accepted only if they contain two
    // unstarted rosters (no actual board or game result fields).
    return !status && normalizeTeams(match).length===2 && normalizeTeams(match).every(t=>t.players.every(p=>!p?.board && !p?.played_as_white && !p?.played_as_black));
  }

  function reportedMatchStart(match) {
    const status = String(match?.status || "").toLowerCase().replace(/[-\s]+/g,"_");
    const start = Number(match?.start_time);
    return ["in_progress","inprogress","started","playing","finished","complete","completed"].includes(status) && Number.isFinite(start) && start>0 ? start*1000 : null;
  }

  function buildHistory(snapshots, observedMatch, liveMatch, observedAt, summarize) {
    const matchStart = reportedMatchStart(observedMatch ?? liveMatch);
    const records = snapshots.filter(s=>registrationSheet(s?.match) && Number.isFinite(archiveTimestamp(s.trackedAt)) && (matchStart===null || archiveTimestamp(s.trackedAt)<=matchStart))
      .sort((a,b)=>archiveTimestamp(a.trackedAt)-archiveTimestamp(b.trackedAt));
    if(!records.length)return {points:[],matchStart};
    const definitions=buildTeamDefinitions(records);
    const points=[];
    const addPoint=(match,trackedAt,isLive=false,archive=null)=>{
      const teams=resolveTeams(match,definitions);
      let summary=null;
      try {summary=summarize(match);}catch(_){}
      const probability=summary?.p2kWinProbability;
      points.push({trackedAt:String(trackedAt||""),isLive,archive,teams,
        p2kName:teams[0]?.name || HOME_NAME,opponentName:teams[1]?.name || "Opponent",
        p2kCount:teams[0]?.players?.length || 0,opponentCount:teams[1]?.players?.length || 0,
        minPlayers:Math.max(0,Number(summary?.minPlayers ?? match?.settings?.min_team_players)||0),
        p2kWinProbability:probability!=null && Number.isFinite(Number(probability)) ? clamp(Number(probability),0,1) : null});
    };
    records.forEach(record=>addPoint(record.match,record.trackedAt,false,record));
    if(matchStart===null && (!observedMatch || registrationSheet(observedMatch)) && registrationSheet(liveMatch) && observedAt && archiveTimestamp(observedAt)>=pointTimestamp(points.at(-1)))addPoint(liveMatch,observedAt,true);
    return {points,matchStart};
  }

  async function hydrateHost(host, context = null) {
    if (!host || host.dataset.p2kHistoryLoaded === "true" || hostsInFlight.has(host)) return;
    const id = matchId(host.dataset.p2kMatchHistory);
    const summarize = window.P2K_MATCH_HISTORY_SUMMARIZER;
    if (!id || typeof summarize !== "function") return;
    hostsInFlight.add(host);
    try {
      const endpoint = window.P2K_MATCH_HISTORY_HOME ? "/api/match-history/" : (window.P2K_SITE_CONFIG?.serverStorage?.matchHistoryEndpoint || "api/match-history/");
      const url = new URL(endpoint, window.location.href);
      url.searchParams.set("match", id);
      const matchingContext = context?.id === id ? context : null;
      const snapshots = await loadArchive(url, matchingContext);
      // A graph cannot be shown without an archived point. Never acquire a live
      // match solely to discover that there is no tracking history.
      if (!snapshots.length || host.isConnected === false) return;
      let liveMatch = matchingContext?.liveMatch || null;
      let observedAt = matchingContext?.observedAt || "";
      if (!matchingContext) {
        try {
          const result = await window.P2K_API_CLIENT?.jsonDetailed?.(`https://api.chess.com/pub/match/${id}`, { cacheMode: "network-only", attempts: 2 });
          if (["MISS", "REFRESH"].includes(result?.cacheState)) {
            liveMatch = result.data;
            observedAt = Number.isFinite(Number(result.fetchedAt)) && Number(result.fetchedAt)>0 ? new Date(Number(result.fetchedAt)).toISOString() : "";
          }
        } catch (_) { /* Archived history remains usable. */ }
      }
      if (host.isConnected === false) return;
      const {points,matchStart}=buildHistory(snapshots,matchingContext?.observedMatch || liveMatch,liveMatch,observedAt,summarize);
      if(!points.length)return;
      renderHistoryHost(host,points,{matchStart,id});
      host.hidden = false;
      host.dataset.p2kHistoryLoaded = "true";
    } catch (_) {
      /* Tracking is optional; absence or server errors must not affect analysis. */
    } finally {
      hostsInFlight.delete(host);
      if (pendingRefreshes.has(host)) {
        const next = pendingRefreshes.get(host);
        pendingRefreshes.delete(host);
        delete host.dataset.p2kHistoryLoaded;
        if (host.isConnected !== false) void hydrateHost(host, next);
      }
    }
  }

  document.addEventListener("keydown", event => {
    if (!openDetailsPanel) return;
    if (event.key === "Escape") { closeDetails(openDetailsPanel); return; }
    if (event.key !== "ArrowLeft" && event.key !== "ArrowRight") return;
    const panel = openDetailsPanel;
    const host = panel.closest(".p2k-match-history");
    const points = panel._p2kPoints || [];
    const current = Number(panel.dataset.index || 0);
    const next = event.key === "ArrowLeft" ? current - 1 : current + 1;
    if (!host || next < 0 || next >= points.length) return;
    event.preventDefault();
    openChanges(host, points, next, null);
  });

  function hydrate(root = document, context = null) {
    const refresh = !context && rootContexts.has(root);
    if (context) rootContexts.set(root, context);
    else context = rootContexts.get(root) || null;
    // Existing tracking controls call hydrate(root) after saving a snapshot.
    // Reload only the archive, and keep the original acquisition timestamp.
    if (refresh && context) context.archivePromise = null;
    root.querySelectorAll?.("[data-p2k-match-history]").forEach(host => {
      if (refresh && hostsInFlight.has(host)) pendingRefreshes.set(host, context);
      else void hydrateHost(host, context);
    });
  }

  window.P2K_MATCH_HISTORY_UI = Object.freeze({ placeholderHTML, hydrate, createContext });
})();
