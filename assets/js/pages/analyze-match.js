/* Standalone single-match analyzer page logic. */
(async () => {
  "use strict";
  if (window.P2K_ADMIN_ACCESS_READY && !(await window.P2K_ADMIN_ACCESS_READY)) return;

  const TGP = window.P2K_TGP_ANALYZER || null;
  const REQUEST_ATTEMPTS = window.P2K_SITE_CONFIG?.api?.defaultAttempts || 3;
  const LEAGUE_ACRONYMS = [...(window.P2K_SITE_CONFIG?.leagueAcronyms || ["1WL", "TCMAC", "KOTML", "TMCL", "WKCL", "PCL", "CW"])];

  const root = document.getElementById("p2kUpcomingAnalyzer");
  const matchForm = document.getElementById("p2kMatchForm");
  const matchInput = document.getElementById("p2kMatchReference");
  const analyzeButton = document.getElementById("p2kAnalyzeButton");
  const statusBox = document.getElementById("p2kStatus");
  const statusText = document.getElementById("p2kStatusText");
  const progressTrack = document.getElementById("p2kProgressTrack");
  const progressBar = document.getElementById("p2kProgressBar");
  const teamSelector = document.getElementById("p2kTeamSelector");
  const teamChoices = document.getElementById("p2kTeamChoices");
  const resultsBox = document.getElementById("p2kResults");
  const chartModal = document.getElementById("p2kChartModal");
  const chartModalTitle = document.getElementById("p2kChartModalTitle");
  const chartModalBody = document.getElementById("p2kChartModalBody");
  const chartModalClose = document.getElementById("p2kChartModalClose");
  const selectedTeamLogo = document.getElementById("p2kSelectedTeamLogo");
  const standaloneLink = document.getElementById("p2kStandaloneLink");

  const state = {
    rawMatch: null,
    matchId: null,
    selectedTeamKey: null,
    preferredClubSlug: "",
    lockedClubScope: false,
    startedMatchData: null,
    ratingResumeActive: false,
    analysis: null,
    clubProfiles: new Map(),
    clubProfileRequests: new Map(),
    historyContext: null,
    logoRequestToken: 0,
    lastChartTrigger: null
  };

  class CancellationError extends Error {
    constructor(message = "The operation was cancelled.") {
      super(message);
      this.name = "CancellationError";
    }
  }

  function escapeHTML(value) {
    return String(value ?? "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;")
      .replace(/'/g, "&#039;");
  }

  function setStatus(message, type = "working", progress = null) {
    statusBox.style.display = "block";
    statusBox.classList.toggle("p2k-error", type === "error");
    statusBox.classList.toggle("p2k-success", type === "success");
    statusText.textContent = message;
    if (progress === null) {
      progressTrack.style.display = "none";
      progressBar.style.width = "0%";
    } else {
      progressTrack.style.display = "block";
      progressBar.style.width = `${Math.max(0, Math.min(100, progress))}%`;
    }
  }

  function parseMatchReference(input) {
    const value = String(input || "").trim();
    if (!value) throw new Error("Enter a match number or URL.");

    if (/^\d+$/.test(value)) return value;

    let decoded = value;
    try { decoded = decodeURIComponent(value); } catch (_) {}

    try {
      const url = new URL(decoded, window.location.href);
      const pathNumbers = url.pathname.match(/\d+/g);
      if (pathNumbers?.length) return pathNumbers[pathNumbers.length - 1];
      const nestedMatch = url.searchParams.get("match") || url.searchParams.get("id");
      if (nestedMatch) return parseMatchReference(nestedMatch);
    } catch (_) {}

    const matches = decoded.match(/\d+/g);
    if (matches?.length) return matches[matches.length - 1];
    throw new Error("No numeric Chess.com match ID was found in that value.");
  }



  function parseClubReference(input) {
    const original = String(input || "").trim();
    if (!original) return "";

    let value = original;
    try { value = decodeURIComponent(value); } catch (_) {}

    try {
      const url = new URL(value, window.location.href);
      const parts = url.pathname.split("/").filter(Boolean);
      const clubIndex = parts.findIndex(part => part.toLowerCase() === "club");
      if (clubIndex >= 0 && parts[clubIndex + 1]) {
        return parts[clubIndex + 1].toLowerCase();
      }
      const pubIndex = parts.findIndex((part, index) =>
        part.toLowerCase() === "pub" && parts[index + 1]?.toLowerCase() === "club"
      );
      if (pubIndex >= 0 && parts[pubIndex + 2]) {
        return parts[pubIndex + 2].toLowerCase();
      }
    } catch (_) {}

    return value
      .replace(/^@+/, "")
      .replace(/^\/+|\/+$/g, "")
      .split(/[?#]/, 1)[0]
      .toLowerCase();
  }

  function slugifyClubName(value) {
    return String(value || "")
      .normalize("NFD")
      .replace(/[\u0300-\u036f]/g, "")
      .toLowerCase()
      .replace(/[^a-z0-9]+/g, "-")
      .replace(/^-+|-+$/g, "");
  }

  function teamEntries(match) {
    return Object.entries(match?.teams || {}).filter(([, team]) => team && typeof team === "object");
  }

  function teamName(team, fallback) {
    return String(team?.name || team?.club?.name || fallback || "Team");
  }



  function teamClubSlug(team) {
    return parseClubReference(team?.["@id"]) ||
      parseClubReference(team?.url) ||
      slugifyClubName(teamName(team, ""));
  }
  /* P2K_SELECTED_TEAM_LOGO */
  function hideSelectedTeamLogo() {
    if (!selectedTeamLogo) return;
    selectedTeamLogo.hidden = true;
    selectedTeamLogo.removeAttribute("src");
    selectedTeamLogo.alt = "";
    selectedTeamLogo.title = "";
  }

  async function updateSelectedTeamLogo() {
    const requestToken = ++state.logoRequestToken;
    const selectedEntry = teamEntries(state.rawMatch)
      .find(([key]) => key === state.selectedTeamKey);

    hideSelectedTeamLogo();
    if (!selectedTeamLogo || !selectedEntry) return;

    const selectedTeam = selectedEntry[1];
    const selectedName = teamName(selectedTeam, selectedEntry[0]);
    const clubSlug = teamClubSlug(selectedTeam);
    if (!clubSlug) return;

    let clubProfile;
    if (state.clubProfiles.has(clubSlug)) {
      clubProfile = state.clubProfiles.get(clubSlug);
    } else {
      let pending = state.clubProfileRequests.get(clubSlug);
      if (!pending) {
        pending = loadJSON(`https://api.chess.com/pub/club/${encodeURIComponent(clubSlug)}`, null, { priority: -100 })
          .then(profile => {
            if (profile) state.clubProfiles.set(clubSlug, profile);
            return profile;
          }).finally(() => state.clubProfileRequests.delete(clubSlug));
        state.clubProfileRequests.set(clubSlug, pending);
      }
      try { clubProfile = await pending; }
      catch (error) {
        console.warn(`Unable to load the ${selectedName} club logo.`, error);
        clubProfile = null;
      }
    }

    if (requestToken !== state.logoRequestToken) return;

    const iconURL = String(clubProfile?.icon || "").trim();
    if (!iconURL) return;

    selectedTeamLogo.onerror = () => {
      if (requestToken === state.logoRequestToken) {
        hideSelectedTeamLogo();
      }
    };
    selectedTeamLogo.src = iconURL;
    selectedTeamLogo.alt = `${selectedName} club logo`;
    selectedTeamLogo.title = selectedName;
    selectedTeamLogo.hidden = false;
  }

  function teamKeyForClub(match, clubReference) {
    const requestedSlug = parseClubReference(clubReference);
    if (!requestedSlug) return null;
    const entries = teamEntries(match);
    const requestedNameSlug = slugifyClubName(requestedSlug);
    const found = entries.find(([, team]) => {
      const teamSlug = teamClubSlug(team);
      return teamSlug === requestedSlug ||
        slugifyClubName(teamName(team, "")) === requestedSlug ||
        slugifyClubName(teamName(team, "")) === requestedNameSlug;
    });
    return found?.[0] || null;
  }

  function normalizeMatchStatus(value) {
    return String(value || "").trim().toLowerCase().replace(/[\s-]+/g, "_");
  }

  function isMatchInProgress(match) {
    return ["in_progress", "inprogress", "started", "playing"].includes(
      normalizeMatchStatus(match?.status)
    );
  }

  function isMatchFinished(match) {
    return ["finished", "complete", "completed"].includes(
      normalizeMatchStatus(match?.status)
    );
  }

  function matchWebURL(match, matchId) {
    const direct = String(match?.url || "").trim();
    if (direct) return direct;
    return `https://www.chess.com/club/matches/${matchId}`;
  }

  function formatStatus(value) {
    const normalized = String(value || "Unknown").replace(/_/g, " ");
    return normalized.charAt(0).toUpperCase() + normalized.slice(1);
  }

  function formatTimeControl(match) {
    const settings = match?.settings || {};
    const timeClass = String(settings.time_class || settings.timeclass || "Daily");
    const days = numericSetting(settings.time_per_move, null);
    if (Number.isFinite(days)) return `${timeClass} — ${days} day${days === 1 ? "" : "s"} per move`;
    return timeClass;
  }



  function delay(milliseconds, signal = null) {
    return new Promise((resolve, reject) => {
      if (signal?.aborted) {
        reject(new CancellationError());
        return;
      }

      const onAbort = () => {
        window.clearTimeout(timer);
        signal?.removeEventListener("abort", onAbort);
        reject(new CancellationError());
      };

      const timer = window.setTimeout(() => {
        signal?.removeEventListener("abort", onAbort);
        resolve();
      }, milliseconds);

      signal?.addEventListener("abort", onAbort, { once: true });
    });
  }

  async function loadJSON(url, signal = null, options = {}) {
    if (signal?.aborted) throw new CancellationError();
    if (!window.P2K_API_CLIENT) throw new Error("P2K_API_CLIENT is not loaded.");
    try {
      return await window.P2K_API_CLIENT.json(url, {
        signal,
        attempts: REQUEST_ATTEMPTS,
        timeoutMs: options.timeoutMs,
        cacheMode: options.networkOnly === true ? "network-only" : "default",
        priority: options.priority
      });
    } catch (error) {
      if (signal?.aborted || error?.category === "cancelled") throw new CancellationError();
      throw error;
    }
  }

  const {numericSetting,ratingBounds,minimumTeamPlayers,maximumTeamPlayers,players,ratedPlayers,selectedLineupRatings,eloExpectedScore,matchOutcomeProbabilities,pairedLineup}=globalThis.P2K_MATCH_LINEUP_MODEL;

  function sumRatings(ratings) {
    return ratings.reduce((sum, rating) => sum + rating, 0);
  }

  function stableHash(value) {
    const stringValue = String(value || "");
    let hash = 2166136261;

    for (let index = 0; index < stringValue.length; index += 1) {
      hash ^= stringValue.charCodeAt(index);
      hash = Math.imul(hash, 16777619);
    }

    return (hash >>> 0).toString(36);
  }

  function ratingBracketStart(rating, bracketSize = 100) {
    return Math.floor(Number(rating) / bracketSize) * bracketSize;
  }

  function percentile(sortedRatings, percentileValue) {
    if (!sortedRatings.length) return null;
    if (sortedRatings.length === 1) return sortedRatings[0];

    const position = (sortedRatings.length - 1) * percentileValue;
    const lowerIndex = Math.floor(position);
    const upperIndex = Math.ceil(position);
    const fraction = position - lowerIndex;

    if (lowerIndex === upperIndex) return sortedRatings[lowerIndex];
    return sortedRatings[lowerIndex] +
      (sortedRatings[upperIndex] - sortedRatings[lowerIndex]) * fraction;
  }

  function summarizeRatings(ratings, ratedRegistrationCount) {
    const sorted = ratings.filter(Number.isFinite).slice().sort((a, b) => a - b);
    const count = sorted.length;

    if (count === 0) {
      return {
        count: 0,
        share: ratedRegistrationCount > 0 ? 0 : null,
        mean: null,
        median: null,
        standardDeviation: null,
        q1: null,
        q3: null,
        minimum: null,
        maximum: null
      };
    }

    const mean = sorted.reduce((sum, rating) => sum + rating, 0) / count;
    const variance = sorted.reduce((sum, rating) => sum + Math.pow(rating - mean, 2), 0) / count;

    return {
      count,
      share: ratedRegistrationCount > 0 ? count / ratedRegistrationCount : null,
      mean,
      median: percentile(sorted, .5),
      standardDeviation: Math.sqrt(variance),
      q1: percentile(sorted, .25),
      q3: percentile(sorted, .75),
      minimum: sorted[0],
      maximum: sorted[sorted.length - 1]
    };
  }

  function buildRatingStatistics(registeredRatings, ratingEligibleRatings) {
    const eligibleSetCounts = new Map();
    ratingEligibleRatings.forEach(rating => {
      eligibleSetCounts.set(rating, (eligibleSetCounts.get(rating) || 0) + 1);
    });

    const nonEligibleRatings = [];
    registeredRatings.forEach(rating => {
      const remaining = eligibleSetCounts.get(rating) || 0;
      if (remaining > 0) {
        eligibleSetCounts.set(rating, remaining - 1);
      } else {
        nonEligibleRatings.push(rating);
      }
    });

    return {
      eligible: summarizeRatings(ratingEligibleRatings, registeredRatings.length),
      nonEligible: summarizeRatings(nonEligibleRatings, registeredRatings.length)
    };
  }

  function buildRatingBracketHistogram(
    registeredRatings1,
    registeredRatings2,
    eligibleRatings1,
    eligibleRatings2,
    bracketSize = 100
  ) {
    const combined = [...registeredRatings1, ...registeredRatings2].filter(Number.isFinite);
    if (combined.length === 0) return [];

    const minimum = ratingBracketStart(Math.min(...combined), bracketSize);
    const maximum = ratingBracketStart(Math.max(...combined), bracketSize);
    const binMap = new Map();

    for (let start = minimum; start <= maximum; start += bracketSize) {
      binMap.set(start, {
        start,
        end: start + bracketSize - 1,
        team1Registered: 0,
        team2Registered: 0,
        team1Eligible: 0,
        team2Eligible: 0
      });
    }

    const addRatings = (ratings, field) => {
      ratings.forEach(rating => {
        if (!Number.isFinite(rating)) return;
        const start = ratingBracketStart(rating, bracketSize);
        if (!binMap.has(start)) {
          binMap.set(start, {
            start,
            end: start + bracketSize - 1,
            team1Registered: 0,
            team2Registered: 0,
            team1Eligible: 0,
            team2Eligible: 0
          });
        }
        binMap.get(start)[field] += 1;
      });
    };

    addRatings(registeredRatings1, "team1Registered");
    addRatings(registeredRatings2, "team2Registered");
    addRatings(eligibleRatings1, "team1Eligible");
    addRatings(eligibleRatings2, "team2Eligible");

    return Array.from(binMap.values())
      .sort((a, b) => a.start - b.start)
      .map(bin => ({
        ...bin,
        team1NonEligible: Math.max(0, bin.team1Registered - bin.team1Eligible),
        team2NonEligible: Math.max(0, bin.team2Registered - bin.team2Eligible)
      }));
  }

  function buildCumulativeRatingData(ratings1, ratings2, step = 100) {
    const team1Ratings = ratings1.filter(Number.isFinite);
    const team2Ratings = ratings2.filter(Number.isFinite);
    const combined = [...team1Ratings, ...team2Ratings];
    if (combined.length === 0) return [];

    const minimumRating = Math.min(...combined);
    const maximumRating = Math.max(...combined);
    const firstThreshold = Math.floor(minimumRating / step) * step;
    const lastThreshold = Math.floor(maximumRating / step) * step;
    const data = [];

    for (let threshold = firstThreshold; threshold <= lastThreshold; threshold += step) {
      data.push({
        threshold,
        team1: team1Ratings.filter(rating => rating >= threshold).length,
        team2: team2Ratings.filter(rating => rating >= threshold).length
      });
    }

    return data;
  }

  function detailedLineupAnalysis(p2kTeam, opponentTeam, bounds, maxPlayers) {
    const p2kRegisteredRatings = ratedPlayers(p2kTeam).map(player => player.rating);
    const opponentRegisteredRatings = ratedPlayers(opponentTeam).map(player => player.rating);
    const paired=pairedLineup(p2kTeam,opponentTeam,bounds,maxPlayers);
    const p2kRatingEligibleRatings=paired.ownEligible;
    const opponentRatingEligibleRatings=paired.opponentEligible;
    const boardCount=paired.boardCount;
    const p2kEligibleRatings=paired.own;
    const opponentEligibleRatings=paired.opponent;
    const p2kEligibleStrength = sumRatings(p2kEligibleRatings);
    const opponentEligibleStrength = sumRatings(opponentEligibleRatings);

    const boardAdvantages = {
      overall: { team1: 0, team2: 0 },
      under50: { team1: 0, team2: 0 },
      from50To100: { team1: 0, team2: 0 },
      over100: { team1: 0, team2: 0 }
    };

    for (let board = 0; board < boardCount; board += 1) {
      const rating1 = p2kEligibleRatings[board];
      const rating2 = opponentEligibleRatings[board];
      const difference = rating1 - rating2;
      const absoluteDifference = Math.abs(difference);
      const advantagedTeam = difference > 0 ? "team1" : difference < 0 ? "team2" : null;

      if (advantagedTeam) {
        boardAdvantages.overall[advantagedTeam] += 1;

        if (absoluteDifference < 50) {
          boardAdvantages.under50[advantagedTeam] += 1;
        } else if (absoluteDifference < 100) {
          boardAdvantages.from50To100[advantagedTeam] += 1;
        } else {
          boardAdvantages.over100[advantagedTeam] += 1;
        }
      }

     }

    const totalAvailablePoints = boardCount * 2;
    const outcomeProbabilities = paired.probabilities;
    /*
     * Use the most likely aggregate result from the half-point score
     * distribution. This guarantees scores ending in .0 or .5 while keeping
     * both teams' predicted totals equal to the points available in the match.
     */
    const predictedScoreTeam1 = outcomeProbabilities.mostLikelyHalfPointUnits / 2;
    const predictedScoreTeam2 = totalAvailablePoints - predictedScoreTeam1;

    return {
      p2kRegisteredStrength: sumRatings(p2kRegisteredRatings),
      opponentRegisteredStrength: sumRatings(opponentRegisteredRatings),
      ratingBracketHistogram: buildRatingBracketHistogram(
        p2kRegisteredRatings,
        opponentRegisteredRatings,
        p2kRatingEligibleRatings,
        opponentRatingEligibleRatings,
        100
      ),
      ratingStatistics: {
        team1: buildRatingStatistics(p2kRegisteredRatings, p2kRatingEligibleRatings),
        team2: buildRatingStatistics(opponentRegisteredRatings, opponentRatingEligibleRatings)
      },
      cumulativeRatingData: buildCumulativeRatingData(
        p2kRegisteredRatings,
        opponentRegisteredRatings,
        100
      ),
      p2kRatingEligibleCount: p2kRatingEligibleRatings.length,
      opponentRatingEligibleCount: opponentRatingEligibleRatings.length,
      p2kEligibleCount: p2kEligibleRatings.length,
      opponentEligibleCount: opponentEligibleRatings.length,
      p2kEligibleStrength,
      opponentEligibleStrength,
      boardCount,
      deltaStrength: p2kEligibleStrength - opponentEligibleStrength,
      boardAdvantages,
      predictedScoreTeam1,
      predictedScoreTeam2,
      p2kWinProbability: outcomeProbabilities.p2kWin,
      opponentWinProbability: outcomeProbabilities.opponentWin,
      drawProbability: outcomeProbabilities.draw
    };
  }

  function compareLineups(p2kRatings, opponentRatings) {
    /* Compare the same number of boards on both sides. */
    const boardCount = Math.min(p2kRatings.length, opponentRatings.length);
    if (boardCount === 0) return null;

    const p2kTotal = p2kRatings.slice(0, boardCount).reduce((sum, rating) => sum + rating, 0);
    const opponentTotal = opponentRatings.slice(0, boardCount).reduce((sum, rating) => sum + rating, 0);

    return {
      boardCount,
      p2kAverage: p2kTotal / boardCount,
      opponentAverage: opponentTotal / boardCount,
      opponentAdvantage: (opponentTotal - p2kTotal) / boardCount
    };
  }

  function matchingLeagueAcronyms(name) {
    const upperName = String(name || "").toUpperCase();
    return LEAGUE_ACRONYMS.filter(acronym => upperName.includes(acronym));
  }

  function compareRecruitmentLineups(p2kRatings, opponentRatings, maxPlayers) {
    const cappedP2K = Number.isFinite(maxPlayers)
      ? p2kRatings.slice(0, maxPlayers)
      : [...p2kRatings];
    const cappedOpponent = Number.isFinite(maxPlayers)
      ? opponentRatings.slice(0, maxPlayers)
      : [...opponentRatings];
    const boardCount = Math.min(cappedP2K.length, cappedOpponent.length);
    let p2kAdvantageBoards = 0;
    let opponentAdvantageBoards = 0;
    let tiedBoards = 0;
    let ratingDelta = 0;

    for (let board = 0; board < boardCount; board += 1) {
      const difference = cappedP2K[board] - cappedOpponent[board];
      ratingDelta += difference;
      if (difference > 0) p2kAdvantageBoards += 1;
      else if (difference < 0) opponentAdvantageBoards += 1;
      else tiedBoards += 1;
    }

    return {
      boardCount,
      p2kAdvantageBoards,
      opponentAdvantageBoards,
      tiedBoards,
      netBoardAdvantage: p2kAdvantageBoards - opponentAdvantageBoards,
      averageRatingDifference: boardCount > 0 ? ratingDelta / boardCount : 0
    };
  }

  function recruitmentTargetReached(comparison, targetBoardCount, isLeagueMatch) {
    if (!comparison || comparison.boardCount < targetBoardCount) return false;

    if (isLeagueMatch) {
      const requiredNetBoardAdvantage = Math.min(targetBoardCount, Math.max(2, Math.ceil(targetBoardCount * .20)));
      const requiredAdvantagedBoards = Math.max(
        requiredNetBoardAdvantage,
        Math.ceil(targetBoardCount * .60)
      );
      return comparison.netBoardAdvantage >= requiredNetBoardAdvantage &&
        comparison.p2kAdvantageBoards >= requiredAdvantagedBoards;
    }

    /* Friendlies aim for parity or a small positive board margin. */
    return comparison.netBoardAdvantage >= 0 && comparison.netBoardAdvantage <= 2;
  }

  function formatStartDate(timestamp) {
    if (!Number.isFinite(timestamp)) return "Start date unavailable";

    return new Intl.DateTimeFormat("en-GB", {
      year: "numeric",
      month: "short",
      day: "2-digit",
      hour: "2-digit",
      minute: "2-digit",
      timeZoneName: "short"
    }).format(new Date(timestamp * 1000));
  }

  function formatMaximumPlayers(value) {
    return Number.isFinite(value) ? String(value) : "No limit";
  }

  function signedValueClass(value) {
    if (value > 0) return "p2k-favorable";
    if (value < 0) return "p2k-unfavorable";
    return "p2k-neutral-value";
  }

  function formatDecimal(value, digits = 1) {
    return Number(value).toLocaleString("en-GB", {
      minimumFractionDigits: digits,
      maximumFractionDigits: digits
    });
  }

  function formatInteger(value) {
    return Number(value).toLocaleString("en-GB", {
      maximumFractionDigits: 0
    });
  }

  function formatPercentage(probability) {
    return `${formatDecimal(probability * 100, 1)}%`;
  }

  function predictionOutcomeClass(details) {
    if (!details || details.boardCount === 0) return "p2k-prediction-neutral";
    if (details.predictedScoreTeam1 > details.predictedScoreTeam2) return "p2k-prediction-positive";
    if (details.predictedScoreTeam1 < details.predictedScoreTeam2) return "p2k-prediction-negative";
    return "p2k-prediction-neutral";
  }

  function escapeAttribute(value) {
    return escapeHTML(value).replace(/`/g, '&#096;');
  }

  function formatStatistic(value, digits = 1) {
    if (!Number.isFinite(value)) return "—";
    return formatDecimal(value, digits);
  }

  function formatStatRange(first, second) {
    if (!Number.isFinite(first) || !Number.isFinite(second)) return "—";
    return `${formatInteger(Math.round(first))}–${formatInteger(Math.round(second))}`;
  }

  function infoMarkHTML(message, accessibleLabel = "Information") {
    const safeMessage = escapeAttribute(message);
    return `<button type="button" class="p2k-info-mark p2k-info-button" aria-expanded="false" aria-controls="p2kSharedInfoPopover" aria-label="${escapeAttribute(accessibleLabel)}: ${safeMessage}" data-p2k-info-message="${safeMessage}">i</button>`;
  }

  function renderRatingStatisticsHTML(statistics, p2kName, opponentName) {
    if (!statistics?.team1 || !statistics?.team2) return "";

    const panel = (teamName, data, accentClass) => {
      const eligible = data.eligible;
      const nonEligible = data.nonEligible;
      const row = (label, eligibleValue, nonEligibleValue) => `
        <tr>
          <td>${escapeHTML(label)}</td>
          <td>${eligibleValue}</td>
          <td>${nonEligibleValue}</td>
        </tr>`;

      return `
        <div class="p2k-stats-panel">
          <div class="p2k-stats-team ${accentClass}">${escapeHTML(teamName)}</div>
          <table class="p2k-stats-table" aria-label="Rating statistics for ${escapeAttribute(teamName)}">
            <thead>
              <tr>
                <th scope="col">Statistic</th>
                <th scope="col" class="p2k-stats-eligible">Eligible</th>
                <th scope="col" class="p2k-stats-noneligible">Non-eligible</th>
              </tr>
            </thead>
            <tbody>
              ${row("Players", formatInteger(eligible.count), formatInteger(nonEligible.count))}
              ${row("Share", eligible.share === null ? "—" : formatPercentage(eligible.share), nonEligible.share === null ? "—" : formatPercentage(nonEligible.share))}
              ${row("Mean", formatStatistic(eligible.mean), formatStatistic(nonEligible.mean))}
              ${row("Median", formatStatistic(eligible.median), formatStatistic(nonEligible.median))}
              ${row("Std. deviation", formatStatistic(eligible.standardDeviation), formatStatistic(nonEligible.standardDeviation))}
              ${row("Q1–Q3", formatStatRange(eligible.q1, eligible.q3), formatStatRange(nonEligible.q1, nonEligible.q3))}
              ${row("Min–max", formatStatRange(eligible.minimum, eligible.maximum), formatStatRange(nonEligible.minimum, nonEligible.maximum))}
            </tbody>
          </table>
        </div>`;
    };

    return `
      <div class="p2k-stats-title">
        Rating distribution statistics
        ${infoMarkHTML("Eligible and non-eligible groups are determined only by the match rating window. The lineup-size limit is applied separately when simulating boards.", "Rating statistics information")}
      </div>
      <div class="p2k-stats-grid">
        ${panel(p2kName, statistics.team1, "p2k-favorable")}
        ${panel(opponentName, statistics.team2, "p2k-unfavorable")}
      </div>
    `;
  }

  function renderRatingHistogramHTML(histogram, statistics, p2kName, opponentName, options = {}) {
    if (!Array.isArray(histogram) || histogram.length === 0) {
      return '<div class="p2k-chart-note">No rating distribution data available.</div>';
    }

    const large = options.large === true;
    const matchKey = String(options.matchKey || "");
    const chartWidth = large
      ? Math.max(1120, 72 + histogram.length * 46)
      : 760;
    const leftPadding = large ? 58 : 46;
    const rightPadding = large ? 20 : 12;
    const topPadding = large ? 20 : 12;
    const bottomPadding = large ? 92 : 82;
    const chartHeight = large ? 380 : 230;
    const chartBottom = topPadding + chartHeight;
    const plotWidth = chartWidth - leftPadding - rightPadding;
    const groupWidth = plotWidth / Math.max(1, histogram.length);
    const baseGap = large ? 2.5 : 1.4;
    const teamGap = large ? 5 : 3;
    const availableForBars = Math.max(4, groupWidth - teamGap - baseGap * 2);
    const barWidth = Math.max(1.5, Math.min(large ? 11 : 7, availableForBars / 4));
    const allCounts = histogram.flatMap(bin => [
      bin.team1Eligible,
      bin.team1NonEligible,
      bin.team2Eligible,
      bin.team2NonEligible
    ]);
    const maximumCount = Math.max(1, ...allCounts);
    const tickStep = Math.max(1, Math.ceil(maximumCount / 5));
    const axisMaximum = Math.ceil(maximumCount / tickStep) * tickStep;
    const hasTeam1NonEligible = histogram.some(bin => bin.team1NonEligible > 0);
    const hasTeam2NonEligible = histogram.some(bin => bin.team2NonEligible > 0);

    let grid = "";
    for (let tick = 0; tick <= axisMaximum; tick += tickStep) {
      const y = chartBottom - (tick / axisMaximum) * chartHeight;
      grid += `
        <line x1="${leftPadding}" y1="${y.toFixed(2)}" x2="${(chartWidth - rightPadding).toFixed(2)}" y2="${y.toFixed(2)}" stroke="rgba(255,255,255,.08)" stroke-width="1" />
        <text x="${leftPadding - 7}" y="${(y + 4).toFixed(2)}" text-anchor="end" fill="#bfb7ae" font-size="${large ? 12 : 10}">${tick}</text>`;
    }

    const barRect = (x, count, fill, opacity, title) => {
      if (count <= 0) return "";
      const height = (count / axisMaximum) * chartHeight;
      const y = chartBottom - height;
      return `
        <rect x="${x.toFixed(2)}" y="${y.toFixed(2)}" width="${barWidth.toFixed(2)}" height="${height.toFixed(2)}" rx="1.5" fill="${fill}" fill-opacity="${opacity}">
          <title>${escapeAttribute(title)}</title>
        </rect>`;
    };

    const bars = histogram.map((bin, index) => {
      const groupX = leftPadding + index * groupWidth;
      const label = `${bin.start}-${bin.end}`;
      const series = [
        { count: bin.team1Eligible, fill: "#91e09a", opacity: 1, title: `${label} | ${p2kName} eligible: ${bin.team1Eligible}` },
        { count: bin.team1NonEligible, fill: "#91e09a", opacity: .34, title: `${label} | ${p2kName} non-eligible: ${bin.team1NonEligible}` },
        { separator: true },
        { count: bin.team2Eligible, fill: "#ff8b79", opacity: 1, title: `${label} | ${opponentName} eligible: ${bin.team2Eligible}` },
        { count: bin.team2NonEligible, fill: "#ff8b79", opacity: .34, title: `${label} | ${opponentName} non-eligible: ${bin.team2NonEligible}` }
      ];
      const visibleBars = series.filter(item => !item.separator && item.count > 0);
      const team1Bars = visibleBars.filter(item => item.fill === "#91e09a");
      const team2Bars = visibleBars.filter(item => item.fill === "#ff8b79");
      const totalWidth = visibleBars.length * barWidth + Math.max(0, visibleBars.length - 1) * baseGap + (team1Bars.length && team2Bars.length ? teamGap : 0);
      let currentX = groupX + (groupWidth - totalWidth) / 2;
      let barsHTML = "";

      team1Bars.forEach((item, itemIndex) => {
        barsHTML += barRect(currentX, item.count, item.fill, item.opacity, item.title);
        currentX += barWidth + baseGap;
      });

      if (team1Bars.length && team2Bars.length) {
        const separatorX = currentX - baseGap / 2 + teamGap / 2;
        barsHTML += `<line x1="${separatorX.toFixed(2)}" y1="${topPadding}" x2="${separatorX.toFixed(2)}" y2="${chartBottom}" stroke="rgba(255,255,255,.12)" stroke-width="1" />`;
        currentX += teamGap;
      }

      team2Bars.forEach(item => {
        barsHTML += barRect(currentX, item.count, item.fill, item.opacity, item.title);
        currentX += barWidth + baseGap;
      });

      const labelX = groupX + groupWidth / 2;
      const labelY = chartBottom + 10;

      return `
        <g>
          ${barsHTML}
          <text
            x="${labelX.toFixed(2)}"
            y="${labelY.toFixed(2)}"
            text-anchor="end"
            fill="#d7cfc5"
            font-size="${large ? 10 : 8}"
            transform="rotate(-90 ${labelX.toFixed(2)} ${labelY.toFixed(2)})"
          >${label}</text>
        </g>`;
    }).join("");

    const expandButton = !large && matchKey
      ? `<button class="p2k-chart-expand" type="button" data-chart-type="distribution" data-match-key="${escapeAttribute(matchKey)}">View larger</button>`
      : "";

    const legendItems = [
      `<span><i class="p2k-chart-swatch" style="background:#91e09a"></i>${escapeHTML(p2kName)}${options.remaining?"":" eligible"}</span>`,
      hasTeam1NonEligible
        ? `<span><i class="p2k-chart-swatch" style="background:rgba(145,224,154,.34)"></i>${escapeHTML(p2kName)} non-eligible</span>`
        : "",
      `<span><i class="p2k-chart-swatch" style="background:#ff8b79"></i>${escapeHTML(opponentName)}${options.remaining?"":" eligible"}</span>`,
      hasTeam2NonEligible
        ? `<span><i class="p2k-chart-swatch" style="background:rgba(255,139,121,.34)"></i>${escapeHTML(opponentName)} non-eligible</span>`
        : ""
    ].filter(Boolean).join("");

    return `
      ${large ? "" : `<div class="p2k-chart-heading"><div class="p2k-chart-title">${options.remaining?"Players with unfinished games by rating bracket (100 Elo)":"Registered players by rating bracket (100 Elo)"}${infoMarkHTML(options.remaining?"Counts of players with unfinished games and usable ratings.":"Bars show registered players in each 100-Elo bracket. Solid bars are rating-eligible; translucent bars are outside the match rating window. Hover or tap a bar for the exact count.", "Rating bracket chart information")}</div>${expandButton}</div>`}
      <div class="p2k-chart-wrap">
        <div class="p2k-chart-scroll">
          <svg class="p2k-chart-svg" width="${chartWidth}" height="${chartBottom + bottomPadding}" viewBox="0 0 ${chartWidth} ${chartBottom + bottomPadding}" role="img" aria-label="${options.remaining?"Players with unfinished games":"Registered eligible and non-eligible players"} by rating bracket for ${escapeAttribute(p2kName)} and ${escapeAttribute(opponentName)}">
            ${grid}
            <line x1="${leftPadding}" y1="${chartBottom}" x2="${chartWidth - rightPadding}" y2="${chartBottom}" stroke="rgba(255,255,255,.22)" stroke-width="1" />
            ${bars}
          </svg>
        </div>
        <div class="p2k-chart-legend">${legendItems}</div>
      </div>
    `;
  }

  function renderCumulativeRatingHTML(data, p2kName, opponentName, options = {}) {
    if (!Array.isArray(data) || data.length === 0) {
      return '<div class="p2k-chart-note">No cumulative rating data available.</div>';
    }

    const large = options.large === true;
    const matchKey = String(options.matchKey || "");
    const chartWidth = large
      ? Math.max(1120, 72 + data.length * 46)
      : 760;
    const leftPadding = large ? 58 : 46;
    const rightPadding = large ? 24 : 14;
    const topPadding = large ? 20 : 12;
    const bottomPadding = large ? 88 : 76;
    const chartHeight = large ? 380 : 230;
    const chartBottom = topPadding + chartHeight;
    const plotWidth = chartWidth - leftPadding - rightPadding;
    const maximumCount = Math.max(1, ...data.flatMap(point => [point.team1, point.team2]));
    const tickStep = Math.max(1, Math.ceil(maximumCount / 5));
    const axisMaximum = Math.ceil(maximumCount / tickStep) * tickStep;

    let grid = "";
    for (let tick = 0; tick <= axisMaximum; tick += tickStep) {
      const y = chartBottom - (tick / axisMaximum) * chartHeight;
      grid += `
        <line x1="${leftPadding}" y1="${y.toFixed(2)}" x2="${(chartWidth - rightPadding).toFixed(2)}" y2="${y.toFixed(2)}" stroke="rgba(255,255,255,.08)" stroke-width="1" />
        <text x="${leftPadding - 7}" y="${(y + 4).toFixed(2)}" text-anchor="end" fill="#bfb7ae" font-size="${large ? 12 : 10}">${tick}</text>`;
    }

    const xForIndex = index => {
      if (data.length === 1) return leftPadding + plotWidth / 2;
      return leftPadding + (index / (data.length - 1)) * plotWidth;
    };
    const yForCount = count => chartBottom - (count / axisMaximum) * chartHeight;

    const team1Points = data.map((point, index) => `${xForIndex(index).toFixed(2)},${yForCount(point.team1).toFixed(2)}`).join(" ");
    const team2Points = data.map((point, index) => `${xForIndex(index).toFixed(2)},${yForCount(point.team2).toFixed(2)}`).join(" ");

    const pointElements = data.map((point, index) => {
      const x = xForIndex(index);
      const y1 = yForCount(point.team1);
      const y2 = yForCount(point.team2);
      const labelY = chartBottom + 10;
      const team1Title = `${point.threshold} Elo and above | ${p2kName}: ${point.team1} registered player${point.team1 === 1 ? "" : "s"}`;
      const team2Title = `${point.threshold} Elo and above | ${opponentName}: ${point.team2} registered player${point.team2 === 1 ? "" : "s"}`;

      return `
        <g>
          <circle cx="${x.toFixed(2)}" cy="${y1.toFixed(2)}" r="${large ? 5 : 3.5}" fill="#91e09a" stroke="#171513" stroke-width="1.5">
            <title>${escapeAttribute(team1Title)}</title>
          </circle>
          <circle cx="${x.toFixed(2)}" cy="${y2.toFixed(2)}" r="${large ? 5 : 3.5}" fill="#ff8b79" stroke="#171513" stroke-width="1.5">
            <title>${escapeAttribute(team2Title)}</title>
          </circle>
          <text
            x="${x.toFixed(2)}"
            y="${labelY.toFixed(2)}"
            text-anchor="end"
            fill="#d7cfc5"
            font-size="${large ? 10 : 8}"
            transform="rotate(-90 ${x.toFixed(2)} ${labelY.toFixed(2)})"
          >${point.threshold}</text>
        </g>`;
    }).join("");

    const expandButton = !large && matchKey
      ? `<button class="p2k-chart-expand" type="button" data-chart-type="cumulative" data-match-key="${escapeAttribute(matchKey)}">View larger</button>`
      : "";

    return `
      ${large ? "" : `<div class="p2k-chart-heading"><div class="p2k-chart-title">${options.remaining?"Cumulative players with unfinished games at or above rating (100 Elo steps)":"Cumulative registered players at or above rating (100 Elo steps)"}${infoMarkHTML(options.remaining?"Each point counts players with unfinished games rated at or above the threshold.":"Each point is the number of registered players rated at or above that 100-Elo threshold. Hover or tap a point for the exact total.", "Cumulative chart information")}</div>${expandButton}</div>`}
      <div class="p2k-chart-wrap">
        <div class="p2k-chart-scroll">
          <svg class="p2k-chart-svg" width="${chartWidth}" height="${chartBottom + bottomPadding}" viewBox="0 0 ${chartWidth} ${chartBottom + bottomPadding}" role="img" aria-label="Cumulative ${options.remaining?"unfinished-game":"registered"} player counts at or above each rating threshold for ${escapeAttribute(p2kName)} and ${escapeAttribute(opponentName)}">
            ${grid}
            <line x1="${leftPadding}" y1="${chartBottom}" x2="${chartWidth - rightPadding}" y2="${chartBottom}" stroke="rgba(255,255,255,.22)" stroke-width="1" />
            <polyline points="${team1Points}" fill="none" stroke="#91e09a" stroke-width="${large ? 3 : 2}" stroke-linejoin="round" stroke-linecap="round" />
            <polyline points="${team2Points}" fill="none" stroke="#ff8b79" stroke-width="${large ? 3 : 2}" stroke-linejoin="round" stroke-linecap="round" />
            ${pointElements}
          </svg>
        </div>
        <div class="p2k-chart-legend">
          <span><i class="p2k-chart-swatch" style="background:#91e09a"></i>${escapeHTML(p2kName)}</span>
          <span><i class="p2k-chart-swatch" style="background:#ff8b79"></i>${escapeHTML(opponentName)}</span>
        </div>
      </div>
    `;
  }

  function buildRecruitmentRecommendation(match, selectedTeam, otherTeam, bounds, maxPlayers, minPlayers, isLeagueMatch, selectedName, otherName) {
    const selectedRatings = ratedPlayers(selectedTeam, bounds).map(player => player.rating);
    const otherRatings = ratedPlayers(otherTeam, bounds).map(player => player.rating);
    /* P2K_MANDATORY_SELECTED_MINIMUM */
    const mandatoryMinimumPlayers = Math.max(
      0,
      Number.isFinite(Number(minPlayers))
        ? Math.floor(Number(minPlayers))
        : 0
    );
    const missingForMinimum = Math.max(
      0,
      mandatoryMinimumPlayers - selectedRatings.length
    );
    const opponentCapacity = Number.isFinite(maxPlayers)
      ? Math.min(maxPlayers, otherRatings.length)
      : otherRatings.length;
    const targetBoardCount = opponentCapacity;
    const current = compareRecruitmentLineups(selectedRatings, otherRatings, maxPlayers);
    const leagueNetBoardTarget = Math.min(
      targetBoardCount,
      Math.max(2, Math.ceil(targetBoardCount * .20))
    );
    const targetLabel = isLeagueMatch
      ? `a significant board advantage for ${selectedName} (at least +${leagueNetBoardTarget} net boards and 60% of boards ahead)`
      : `a balanced lineup or a small ${selectedName} board advantage`;

    if (selectedTeam?.locked === true) {
      return {
        needsRecruitment: false,
        isLeagueMatch,
        targetLabel,
        summary: `Recruitment is unavailable because ${selectedName} is locked.`,
        detail: "The recommendation is informational only; registrations can no longer be added."
      };
    }

    if (targetBoardCount === 0 && missingForMinimum === 0) {
      return {
        needsRecruitment: false,
        isLeagueMatch,
        targetLabel,
        summary: "No recruitment recommendation is available yet.",
        detail: `${otherName} has no rating-eligible registered lineup to compare.`
      };
    }

    const friendlyTargetAlreadyExceeded =
      !isLeagueMatch &&
      current.boardCount >= targetBoardCount &&
      current.netBoardAdvantage > 2;

    if (
      missingForMinimum === 0 &&
      (
        friendlyTargetAlreadyExceeded ||
        recruitmentTargetReached(
          current,
          targetBoardCount,
          isLeagueMatch
        )
      )
    ) {
      return {
        needsRecruitment: false,
        isLeagueMatch,
        targetLabel,
        summary: friendlyTargetAlreadyExceeded
          ? `No recruitment needed: ${selectedName} already exceeds the friendly-match target.`
          : "No recruitment needed: the target lineup balance is already reached.",
        detail: `Current board balance: ${selectedName} ${current.p2kAdvantageBoards}, ${otherName} ${current.opponentAdvantageBoards}, ` +
          `${current.tiedBoards} tied across ${current.boardCount} paired board${current.boardCount === 1 ? "" : "s"}.`
      };
    }

    const missingForFullComparison = Math.max(
      0,
      targetBoardCount - selectedRatings.length,
      missingForMinimum
    );
    const observedTopRating = Math.max(1800, selectedRatings[0] || 0, otherRatings[0] || 0);
    const maximumCandidateRating = Number.isFinite(bounds.maximum)
      ? Math.min(3000, bounds.maximum)
      : Math.min(3000, Math.ceil((observedTopRating + 400) / 25) * 25);
    const minimumCandidateRating = Math.max(100, bounds.minimum);
    if (minimumCandidateRating > maximumCandidateRating) return {
      needsRecruitment: false, feasible: false, isLeagueMatch, targetLabel,
      summary: "No valid recruitment rating range can be modeled.",
      detail: "Check the match rating restrictions."
    };
    const candidates = new Set([minimumCandidateRating, maximumCandidateRating]);
    for (let r=Math.ceil(minimumCandidateRating/25)*25; r<=maximumCandidateRating; r+=25) candidates.add(r);
    const candidateRatings = [...candidates].sort((a,b)=>a-b);
    const maximumRecruitCount = Math.max(
      missingForFullComparison,
      Math.min(
        12,
        Math.max(
          Number.isFinite(maxPlayers) ? Math.min(maxPlayers, 8) : 6,
          1
        )
      )
    );

    let solution = null;
    for (let recruitCount = Math.max(1, missingForFullComparison); recruitCount <= maximumRecruitCount && !solution; recruitCount += 1) {
      for (const candidateRating of candidateRatings) {
        const projectedRatings = [
          ...selectedRatings,
          ...Array.from({ length: recruitCount }, () => candidateRating)
        ].sort((a, b) => b - a);
        const projected = compareRecruitmentLineups(projectedRatings, otherRatings, maxPlayers);
        const minimumReached =
          projectedRatings.length >= mandatoryMinimumPlayers;
        const lineupTargetReached =
          targetBoardCount === 0 ||
          recruitmentTargetReached(
            projected,
            targetBoardCount,
            isLeagueMatch
          );
        if (minimumReached && lineupTargetReached) {
          solution = { recruitCount, candidateRating, projected };
          break;
        }
      }
    }

    if (!solution) {
      const fallbackCount = Math.max(1, missingForFullComparison);
      return {
        needsRecruitment: true,
        feasible: false,
        isLeagueMatch,
        targetLabel,
        summary: `Recruit at least ${fallbackCount} of the strongest eligible player${fallbackCount === 1 ? "" : "s"} available for ${selectedName}.`,
        detail: `Aim for ${targetLabel}. Players rated around ${maximumCandidateRating}${Number.isFinite(bounds.maximum) ? ` (maximum modeled within the ${bounds.maximum} rating cap)` : "+"} would provide the strongest available improvement, although the target is not guaranteed by the current model.`
      };
    }

    const rangeMaximum = Number.isFinite(bounds.maximum)
      ? Math.min(bounds.maximum, solution.candidateRating + 99)
      : solution.candidateRating + 99;
    const countText = `${solution.recruitCount} eligible player${solution.recruitCount === 1 ? "" : "s"}`;
    const ratingText = rangeMaximum > solution.candidateRating
      ? `${solution.candidateRating}–${Math.floor(rangeMaximum)}`
      : String(solution.candidateRating);

    return {
      needsRecruitment: true,
      feasible: true,
      isLeagueMatch,
      targetLabel,
      summary: `Recruit ${countText} rated approximately ${ratingText} for ${selectedName}.`,
      detail: `This is the lowest tested recruitment profile reaching ${targetLabel}. Projected board balance: ` +
        `${selectedName} ${solution.projected.p2kAdvantageBoards}, ${otherName} ${solution.projected.opponentAdvantageBoards}, ` +
        `${solution.projected.tiedBoards} tied across ${solution.projected.boardCount} board${solution.projected.boardCount === 1 ? "" : "s"}.`
    };
  }



  function currentTeamScore(team) {
    const score = Number(team?.score);
    return Number.isFinite(score) ? score : 0;
  }

  function finishedScorePanelHTML(analysis) {
    if (!isMatchFinished(analysis.raw)) return "";
    const selectedScore = currentTeamScore(analysis.selectedTeam);
    const otherScore = currentTeamScore(analysis.otherTeam);
    const outcomeClass = selectedScore > otherScore
      ? "p2k-prediction-positive"
      : selectedScore < otherScore
        ? "p2k-prediction-negative"
        : "p2k-prediction-neutral";
    return `
      <div class="p2k-prediction-panel ${outcomeClass}">
        <table class="p2k-detail-table" aria-label="Final match score">
          <thead><tr>
            <th scope="col">Final result</th>
            <th scope="col" class="p2k-team-column-selected">${escapeHTML(analysis.selectedName)}</th>
            <th scope="col" class="p2k-team-column-other">${escapeHTML(analysis.otherName)}</th>
          </tr></thead>
          <tbody><tr>
            <td>Final score</td>
            <td class="p2k-team-column-selected">${formatDecimal(selectedScore, 1)}</td>
            <td class="p2k-team-column-other">${formatDecimal(otherScore, 1)}</td>
          </tr></tbody>
        </table>
      </div>`;
  }

  function inProgressProjectionHTML(analysis) {
    const historyChart = window.P2K_MATCH_HISTORY_UI?.placeholderHTML?.(analysis.raw?.["@id"] || analysis.raw?.url || state.matchId) || "";
    const p = analysis.startedProjection;
    if (!p) return '<div class="p2k-detail-line">Ongoing match data unavailable.</div>'+historyChart;
    const [a,b] = [analysis.selectedName,analysis.otherName];
    const show = value => value == null ? "—" : formatDecimal(value,1);
    const interval = value => value ? value.map(show).join("–") : "—";
    const pct = value => value == null ? "—" : formatPercentage(Math.max(0,Math.min(1,value)));
    const row = (label,x,y) => `<tr><td>${label}</td><td class="p2k-team-column-selected">${x}</td><td class="p2k-team-column-other">${y}</td></tr>`;
    const outcome = p.guaranteed ? (p.guaranteed==="draw"?"The match is mathematically drawn.":(p.guaranteed==="win"?a:b)+" has mathematically secured the win.") : "";
    const scoreBar = p.scores ? `<div class="p2k-ongoing-score-bar" role="img" aria-label="${escapeAttribute(a)}: ${show(p.scores[0])}; ${escapeAttribute(b)}: ${show(p.scores[1])}; ${p.remaining} games remaining"><span style="width:${100*p.scores[0]/p.total}%"></span><span style="width:${100*p.remaining/p.total}%"></span><span style="width:${100*p.scores[1]/p.total}%"></span></div><div class="p2k-ongoing-score-label">${p.total-p.remaining} / ${p.total} games completed · ${p.remaining} remaining</div>` : "";
    const charts = analysis.startedCharts;
    const acquisition = p.acquisition;
    const coverage = [0,1].map(side=>{
      const players=new Map(p.rows.filter(r=>r.remaining).map(r=>[r.names[side],r.ratings[side]]));
      return {total:players.size,rated:[...players.values()].filter(Boolean).length};
    });
    const coverageText = `${a}: ${coverage[0].rated}/${coverage[0].total} · ${b}: ${coverage[1].rated}/${coverage[1].total}`;
    const showRatingCharts = charts && coverage.every(c=>c.rated>0);
    const partialCoverage = coverage.some(c=>c.rated<c.total);
    const resumable = !p.issues.length && (acquisition.pending||acquisition.failed);
    const neutralOnly = !p.issues.length&&p.remaining>0&&p.neutral===p.remaining;
    const sourceCounts = {};
    p.ratingSources.forEach(r=>sourceCounts[r.source]=(sourceCounts[r.source]||0)+1);
    const sourceText = Object.entries(sourceCounts).map(([source,n])=>n+" "+source).join(" · ") || "No usable ratings";
    const rated = p.ratingSources.length - (sourceCounts["Match start"]||0);
    const timestamps = p.ratingSources.map(r=>r.stamp).filter(Number.isFinite);
    const oldest = timestamps.length?new Intl.DateTimeFormat("en-GB",{dateStyle:"medium",timeStyle:"short"}).format(new Date(Math.min(...timestamps))):"—";
    const player = (label,r) => `${escapeHTML(label)}${r?` <span class="p2k-board-player-rating">(${formatInteger(r.rating)} · ${escapeHTML(r.source)})</span>`:""}`;
    const rows = p.rows.map(r=>`<tr><td>${r.number}</td><td class="p2k-team-column-selected">${player(r.labels[0],r.ratings[0])}</td><td class="p2k-team-column-other">${player(r.labels[1],r.ratings[1])}</td><td>${r.score.map(show).join("–")}${r.rawScore?` <span class="p2k-board-player-rating" title="Recorded game score: ${r.rawScore.map(show).join("–")}">· Fair Play adjusted</span>`:""}</td><td>${r.remaining}</td><td>${p.issues.length||!r.remaining?"—":formatDecimal(r.expected,2)}</td></tr>`).join("");
    return `
      <div class="p2k-expanded-details">
        <div class="p2k-perspective-note">Green accents represent ${escapeHTML(a)}; red accents represent ${escapeHTML(b)}.</div>
        <div class="p2k-prediction-panel ${p.guaranteed==="win"?"p2k-prediction-positive":p.guaranteed==="loss"?"p2k-prediction-negative":"p2k-prediction-neutral"}">
          <table class="p2k-detail-table" aria-label="Ongoing match forecast"><thead><tr><th>Ongoing match forecast${neutralOnly?" — neutral-only estimate":""}${infoMarkHTML("Completed points remain fixed. Current variant-specific player ratings estimate the remaining games using the same Elo half-point probability model as registration. No board position is evaluated. Intervals assume independent outcomes.", "Forecast methodology")}</th><th class="p2k-team-column-selected">${escapeHTML(a)}</th><th class="p2k-team-column-other">${escapeHTML(b)}</th></tr></thead><tbody>
          ${row("Current score",show(p.scores?.[0]),show(p.scores?.[1]))}
          ${row("Most likely final score",show(p.mode?.[0]),show(p.mode?.[1]))}
          ${row("Expected final score",show(p.expected?.[0]),show(p.expected?.[1]))}
          ${row("Central 80% interval",interval(p.interval?.[0]),interval(p.interval?.[1]))}
          ${row("Possible final score range",p.scores?interval([p.scores[0],p.scores[0]+p.remaining]):"—",p.scores?interval([p.scores[1],p.scores[1]+p.remaining]):"—")}
          ${row("Match win probability",pct(p.probabilities?.win),pct(p.probabilities?.loss))}
          <tr><td>Match draw probability</td><td colspan="2">${pct(p.probabilities?.draw)}</td></tr></tbody></table>
          ${scoreBar}
          ${p.fairPlay?.adjustedBoards?`<div class="p2k-live-projection-note">Official Fair Play adjustments included on ${p.fairPlay.adjustedBoards} board${p.fairPlay.adjustedBoards===1?"":"s"} (${escapeHTML(a)} ${p.fairPlay.delta[0]>0?"+":""}${show(p.fairPlay.delta[0])}; ${escapeHTML(b)} ${p.fairPlay.delta[1]>0?"+":""}${show(p.fairPlay.delta[1])} points).</div>`:""}
          ${outcome?`<div class="p2k-live-projection-note">${escapeHTML(outcome)}</div>`:""}
          ${p.issues.length?`<div class="p2k-live-projection-note p2k-projection-warning">Board results do not reconcile with the official score. A statistical forecast is unavailable.</div>`:p.neutral?`<div class="p2k-live-projection-note p2k-projection-warning">${p.neutral} unfinished games lack a usable paired rating and use a neutral 50% expected score.</div>`:""}
        </div>
        ${!p.issues.length&&p.remaining? `<div class="p2k-detail-line"><strong>Rating coverage:</strong> ${escapeHTML(coverageText)}. ${partialCoverage?"Only players with usable ratings are represented; this is not the full remaining lineup.":""} ${!showRatingCharts?"Comparative rating plots are unavailable until both teams have usable ratings.":""}</div>
        <div class="p2k-detail-line">Rating acquisition: ${acquisition.current} current · ${acquisition.pending} pending · ${acquisition.failed} failed · ${acquisition.unavailable} unavailable. ${p.remaining-p.neutral}/${p.remaining} unfinished games with paired ratings.
        ${resumable?`<button type="button" class="p2k-chart-expand" data-rating-resume ${state.ratingResumeActive?"disabled":""}>${state.ratingResumeActive?"Resuming ratings…":"Resume rating acquisition"}</button>`:""}</div>`:""}
        ${showRatingCharts?renderCumulativeRatingHTML(charts.cumulativeRatingData,a,b,{remaining:true,matchKey:analysis.cacheKey}):""}
        ${showRatingCharts?renderRatingHistogramHTML(charts.ratingBracketHistogram,{},a,b,{remaining:true,matchKey:analysis.cacheKey}):""}
        ${historyChart}
        <details class="p2k-board-projection-details"><summary>Board-by-board results and projection (${p.rows.length} boards)</summary>
          <div class="p2k-board-projection-scroll"><table class="p2k-board-projection-table"><thead><tr><th>Board</th><th>${escapeHTML(a)}</th><th>${escapeHTML(b)}</th><th>Current score</th><th>Games left</th><th>Expected remaining points for ${escapeHTML(a)}</th></tr></thead><tbody>${rows}</tbody></table></div>
        </details>
        <details class="p2k-board-projection-details"><summary>Forecast data and diagnostics</summary>
          <div class="p2k-detail-line">Current ratings: ${rated}/${p.needed} needed · ${escapeHTML(sourceText)}. Oldest current rating observation: ${escapeHTML(oldest)}. Current ratings are reused for at most one hour; match-start ratings are labelled separately. Graphs include only players with unfinished games and usable ratings, once per player. Ratings are not used to realign boards or remove unrated players.</div>
          ${p.issues.length?`<ul>${[...new Set(p.issues)].map(issue=>`<li>${escapeHTML(issue)}</li>`).join("")}</ul>`:""}
        </details>
      </div>`;
  }

  async function fetchOngoingGreenRatings(names,variant) {
    const controller=new AbortController(),timer=setTimeout(()=>controller.abort(),5000);
    try {
      const url="server/team-points/public/analyzer-green-ratings.php?names="+encodeURIComponent(names.join(","))+"&variant="+encodeURIComponent(variant);
      const response=await fetch(url,{credentials:"same-origin",cache:"no-store",signal:controller.signal});
      if(!response.ok)return {};
      const body=await response.json();return body.ok?body.ratings:{};
    } finally {clearTimeout(timer);}
  }

  function standardPredictionPanelHTML(analysis) {
    const details = analysis.details;
    return `
      <div class="p2k-prediction-panel ${predictionOutcomeClass(details)}">
        <table class="p2k-detail-table" aria-label="Predicted match result">
          <thead>
            <tr>
              <th scope="col">Prediction${infoMarkHTML("Win probabilities are computed from the Elo expected score of every simulated pairing over two games per board, using half-point score units so draws are included. Predicted scores use the most likely aggregate half-point result and therefore always end in .0 or .5.", "Prediction methodology")}</th>
              <th scope="col" class="p2k-team-column-selected">${escapeHTML(analysis.selectedName)}</th>
              <th scope="col" class="p2k-team-column-other">${escapeHTML(analysis.otherName)}</th>
            </tr>
          </thead>
          <tbody>
            <tr>
              <td>Predicted score</td>
              <td class="p2k-team-column-selected">${formatDecimal(details.predictedScoreTeam1, 1)}</td>
              <td class="p2k-team-column-other">${formatDecimal(details.predictedScoreTeam2, 1)}</td>
            </tr>
            <tr>
              <td>Match win probability</td>
              <td class="p2k-team-column-selected">${formatPercentage(details.p2kWinProbability)}</td>
              <td class="p2k-team-column-other">${formatPercentage(details.opponentWinProbability)}</td>
            </tr>
            <tr>
              <td>Match draw probability</td>
              <td colspan="2"><span class="p2k-neutral-value">${formatPercentage(details.drawProbability)}</span></td>
            </tr>
          </tbody>
        </table>
      </div>`;
  }

  function predictionPanelHTML(analysis) {
    if (isMatchInProgress(analysis.raw)) return inProgressProjectionHTML(analysis);
    if (isMatchFinished(analysis.raw)) return finishedScorePanelHTML(analysis);
    return standardPredictionPanelHTML(analysis);
  }

  function analyzePerspective(rawMatch, selectedTeamKey) {
    const entries = teamEntries(rawMatch);
    if (entries.length !== 2) throw new Error("This match does not expose exactly two teams in the Chess.com API response.");

    const selectedEntry = entries.find(([key]) => key === selectedTeamKey) || entries[0];
    const otherEntry = entries.find(([key]) => key !== selectedEntry[0]);
    const selectedTeam = selectedEntry[1];
    const otherTeam = otherEntry[1];
    const selectedName = teamName(selectedTeam, "Selected team");
    const otherName = teamName(otherTeam, "Other team");
    const bounds = ratingBounds(rawMatch);
    const maxPlayers = maximumTeamPlayers(rawMatch);
    const minPlayers = minimumTeamPlayers(rawMatch);
    const selectedLineup = selectedLineupRatings(selectedTeam, maxPlayers, bounds);
    const otherLineup = selectedLineupRatings(otherTeam, maxPlayers, bounds);
    const details = detailedLineupAnalysis(selectedTeam, otherTeam, bounds, maxPlayers);
    const selectedEligibleCount = ratedPlayers(selectedTeam, bounds).length;
    const configuredClubKey = teamKeyForClub(rawMatch, window.P2K_SITE_CONFIG?.clubSlug || "promote-to-king");
    const configuredClubEntry = entries.find(([key]) => key === configuredClubKey);
    const configuredClubEligibleCount = configuredClubEntry ? ratedPlayers(configuredClubEntry[1], bounds).length : selectedEligibleCount;
    if (minPlayers > 0 && configuredClubEligibleCount < minPlayers) {
      const configuredClubIsSelected = !configuredClubKey || selectedEntry[0] === configuredClubKey;
      details.p2kWinProbability = configuredClubIsSelected ? 0 : 1;
      details.opponentWinProbability = configuredClubIsSelected ? 1 : 0;
      details.drawProbability = 0;
      details.minimumEligibilityForfeit = true;
    }
    const lineupComparison = compareLineups(selectedLineup, otherLineup);
    const isLeagueMatch = matchingLeagueAcronyms(rawMatch?.name).length > 0;

    const startedProjection = isMatchInProgress(rawMatch) && state.startedMatchData?.match === rawMatch
      ? window.P2K_ONGOING_MATCH.project(state.startedMatchData,selectedEntry[0],eloExpectedScore) : null;
    const startedRatings = [0,1].map(side=>[...new Map((startedProjection?.rows||[]).filter(r=>r.remaining&&r.ratings[side]).map(r=>[r.names[side],r.ratings[side].rating])).values()]);
    const startedCharts = startedProjection ? {
      cumulativeRatingData:buildCumulativeRatingData(...startedRatings),
      ratingBracketHistogram:buildRatingBracketHistogram(...startedRatings,...startedRatings)
    }:null;
    return {
      raw: rawMatch,
      selectedTeamKey: selectedEntry[0],
      otherTeamKey: otherEntry[0],
      selectedTeam,
      otherTeam,
      selectedName,
      otherName,
      selectedPlayerCount: players(selectedTeam).length,
      otherPlayerCount: players(otherTeam).length,
      selectedEligibleCount: ratedPlayers(selectedTeam, bounds).length,
      otherEligibleCount: ratedPlayers(otherTeam, bounds).length,
      bounds,
      maxPlayers,
      minPlayers,
      details,
      lineupComparison,
      isLeagueMatch,
      startedProjection, startedCharts,
      recruitmentRecommendation: buildRecruitmentRecommendation(
        rawMatch,
        selectedTeam,
        otherTeam,
        bounds,
        maxPlayers,
        minPlayers,
        isLeagueMatch,
        selectedName,
        otherName
      ),
      cacheKey: `single_${stableHash(state.matchId || rawMatch?.["@id"] || rawMatch?.url || rawMatch?.name)}`
    };
  }

  window.P2K_MATCH_HISTORY_SUMMARIZER = rawMatch => {
    const p2kKey = teamKeyForClub(rawMatch, TGP?.clubSlug || window.P2K_SITE_CONFIG?.clubSlug || "promote-to-king") || teamEntries(rawMatch)[0]?.[0];
    if (!p2kKey) return null;
    const analysis = analyzePerspective(rawMatch, p2kKey);
    if (!analysis?.details) return null;
    return {
      p2kName: analysis.selectedName || "Promote to King",
      opponentName: analysis.otherName || "Opponent",
      p2kCount: analysis.selectedPlayerCount,
      opponentCount: analysis.otherPlayerCount,
      minPlayers: analysis.minPlayers,
      p2kWinProbability: analysis.details.p2kWinProbability
    };
  };

  function recruitmentPanelHTML(analysis) {
    if (isMatchInProgress(analysis.raw) || isMatchFinished(analysis.raw)) return "";
    const recommendation = analysis.recruitmentRecommendation;
    if (!recommendation) return "";
    const panelClass = recommendation.needsRecruitment
      ? "p2k-recruitment-panel p2k-recruitment-needed"
      : "p2k-recruitment-panel p2k-recruitment-ready";
    const goalInformation = analysis.isLeagueMatch
      ? `League matches must first reach the minimum-player requirement, then target a significant ${analysis.selectedName} board advantage: at least a 20% net board margin and at least 60% of paired boards rated in its favour.`
      : `Friendly matches must first reach the minimum-player requirement, then target parity or a small ${analysis.selectedName} board advantage. The model recommends the lowest tested player count and rating threshold that reaches at least an even board balance.`;
    return `
      <div class="${panelClass}">
        <div class="p2k-recruitment-title">
          Recruitment recommendation
          ${infoMarkHTML(goalInformation, "Recruitment target")}
        </div>
        <div class="p2k-recruitment-main">${escapeHTML(recommendation.summary)}</div>
        <div class="p2k-recruitment-meta">${escapeHTML(recommendation.detail)}</div>
      </div>`;
  }

  function detailedInfoHTML(analysis) {
    if (isMatchInProgress(analysis.raw)) return inProgressProjectionHTML(analysis);
    if (isMatchFinished(analysis.raw) && !analysis.details.boardCount) return finishedScorePanelHTML(analysis) + (window.P2K_MATCH_HISTORY_UI?.placeholderHTML?.(analysis.raw?.["@id"] || analysis.raw?.url || state.matchId) || "");
    const details = analysis.details;
    const selectedName = analysis.selectedName;
    const otherName = analysis.otherName;

    const registrationTable = `
      <table class="p2k-detail-table" aria-label="Team registration and strength comparison">
        <thead>
          <tr>
            <th scope="col">Registration data</th>
            <th scope="col" class="p2k-team-column-selected">${escapeHTML(selectedName)}</th>
            <th scope="col" class="p2k-team-column-other">${escapeHTML(otherName)}</th>
          </tr>
        </thead>
        <tbody>
          <tr>
            <td>Registered players</td>
            <td class="p2k-team-column-selected">${formatInteger(analysis.selectedPlayerCount)}</td>
            <td class="p2k-team-column-other">${formatInteger(analysis.otherPlayerCount)}</td>
          </tr>
          <tr>
            <td>Rating-eligible players</td>
            <td class="p2k-team-column-selected">${formatInteger(details.p2kRatingEligibleCount)}</td>
            <td class="p2k-team-column-other">${formatInteger(details.opponentRatingEligibleCount)}</td>
          </tr>
          <tr>
            <td>Total strength</td>
            <td class="p2k-team-column-selected">${formatInteger(details.p2kRegisteredStrength)}</td>
            <td class="p2k-team-column-other">${formatInteger(details.opponentRegisteredStrength)}</td>
          </tr>
          <tr>
            <td>Eligible lineup strength (${details.boardCount} board${details.boardCount === 1 ? "" : "s"})</td>
            <td class="p2k-team-column-selected">${formatInteger(details.p2kEligibleStrength)}</td>
            <td class="p2k-team-column-other">${formatInteger(details.opponentEligibleStrength)}</td>
          </tr>
        </tbody>
      </table>`;

    const cumulative = renderCumulativeRatingHTML(
      details.cumulativeRatingData,
      selectedName,
      otherName,
      { matchKey: analysis.cacheKey }
    );
    const histogram = renderRatingHistogramHTML(
      details.ratingBracketHistogram,
      details.ratingStatistics,
      selectedName,
      otherName,
      { matchKey: analysis.cacheKey }
    );
    const statistics = renderRatingStatisticsHTML(
      details.ratingStatistics,
      selectedName,
      otherName
    );
    const historyChart = window.P2K_MATCH_HISTORY_UI?.placeholderHTML?.(
      analysis.raw?.["@id"] || analysis.raw?.url || state.matchId
    ) || "";

    if (details.boardCount === 0) {
      return `
        <div class="p2k-expanded-details">
          <div class="p2k-perspective-note">Green accents represent ${escapeHTML(selectedName)}; red accents represent ${escapeHTML(otherName)}.</div>
          ${registrationTable}
          ${recruitmentPanelHTML(analysis)}
          <div class="p2k-detail-line">Detailed lineup prediction is unavailable because no rating-eligible board can be paired.</div>
          ${cumulative}
          ${histogram}
          ${historyChart}
          ${statistics}
        </div>`;
    }

    const advantage = details.boardAdvantages;
    const ratingRow = (label, pair) => `
      <tr>
        <td>${escapeHTML(label)}</td>
        <td class="p2k-team-column-selected">${formatInteger(pair.team1)}</td>
        <td class="p2k-team-column-other">${formatInteger(pair.team2)}</td>
      </tr>`;

    return `
      <div class="p2k-expanded-details">
        <div class="p2k-perspective-note">Green accents represent ${escapeHTML(selectedName)}; red accents represent ${escapeHTML(otherName)}.</div>
        ${registrationTable}
        ${recruitmentPanelHTML(analysis)}

        <div class="p2k-detail-line">
          <span class="p2k-detail-label">Delta strength over eligible boards (${escapeHTML(selectedName)} − ${escapeHTML(otherName)}):</span>
          <span class="${signedValueClass(details.deltaStrength)}">${formatInteger(details.deltaStrength)}</span>
        </div>

        <div class="p2k-rating-title">Rating board advantage:</div>
        <table class="p2k-detail-table" aria-label="Rating board advantage">
          <thead>
            <tr>
              <th scope="col">Rating difference</th>
              <th scope="col" class="p2k-team-column-selected">${escapeHTML(selectedName)}</th>
              <th scope="col" class="p2k-team-column-other">${escapeHTML(otherName)}</th>
            </tr>
          </thead>
          <tbody>
            ${ratingRow("Overall", advantage.overall)}
            ${ratingRow("]0..50[", advantage.under50)}
            ${ratingRow("[50..100[", advantage.from50To100)}
            ${ratingRow("100+", advantage.over100)}
          </tbody>
        </table>

        <hr class="p2k-detail-separator">

        ${predictionPanelHTML(analysis)}

        ${cumulative}
        ${histogram}
        ${historyChart}
        ${statistics}
      </div>`;
  }

  function renderTeamSelector() {
    if (state.lockedClubScope) {
      teamChoices.innerHTML = "";
      teamSelector.hidden = true;
      return;
    }
    const entries = teamEntries(state.rawMatch);
    teamChoices.innerHTML = entries.map(([key, team]) => `
      <label>
        <input type="radio" name="p2kSelectedTeam" value="${escapeAttribute(key)}" ${key === state.selectedTeamKey ? "checked" : ""}>
        <span>${escapeHTML(teamName(team, key))}</span>
      </label>`).join("");
    teamSelector.hidden = false;
  }

  function renderAnalysis() {
    if (!state.rawMatch || !state.analysis) return;
    const analysis = state.analysis;
    const raw = state.rawMatch;
    const startTimestamp = Number(raw?.start_time);
    const startText = Number.isFinite(startTimestamp) ? formatStartDate(startTimestamp) : "Start date unavailable";
    const boundsText = `${Number.isFinite(analysis.bounds.minimum) ? analysis.bounds.minimum : 0}–${Number.isFinite(analysis.bounds.maximum) ? analysis.bounds.maximum : "No limit"}`;
    const matchName = String(raw?.name || `Match ${state.matchId}`);
    const matchURL = matchWebURL(raw, state.matchId);
    const lineup = analysis.lineupComparison;
    const lineupText = isMatchInProgress(raw) ? `${raw.boards || "?"} actual boards · ${analysis.startedProjection?.remaining ?? "?"} unfinished games` : lineup
      ? `${analysis.selectedName} ${Math.round(lineup.p2kAverage)} vs ${analysis.otherName} ${Math.round(lineup.opponentAverage)} across ${lineup.boardCount} board${lineup.boardCount === 1 ? "" : "s"}`
      : "No eligible paired lineup is currently available.";

    resultsBox.innerHTML = `
      <section class="p2k-match-summary">
        <div class="p2k-match-summary-title">
          <a href="${escapeAttribute(matchURL)}" target="_blank" rel="noopener noreferrer">${escapeHTML(matchName)}</a>
        </div>
        <div class="p2k-summary-grid">
          <div class="p2k-summary-item"><strong>Match ID:</strong> ${escapeHTML(state.matchId)}</div>
          <div class="p2k-summary-item"><strong>Status:</strong> ${escapeHTML(formatStatus(raw?.status))}</div>
          <div class="p2k-summary-item"><strong>Start:</strong> ${escapeHTML(startText)}</div>
          <div class="p2k-summary-item"><strong>Time control:</strong> ${escapeHTML(formatTimeControl(raw))}</div>
          <div class="p2k-summary-item"><strong>Rating window:</strong> ${escapeHTML(boundsText)}</div>
          <div class="p2k-summary-item"><strong>Players per team:</strong> min ${analysis.minPlayers || 0}, max ${escapeHTML(formatMaximumPlayers(analysis.maxPlayers))}</div>
          <div class="p2k-summary-item" style="grid-column:1/-1"><strong>${isMatchInProgress(raw) ? "Match progress" : "Projected lineup"}:</strong> ${escapeHTML(lineupText)}</div>
        </div>
      </section>
      ${detailedInfoHTML(analysis)}`;
    window.P2K_MATCH_HISTORY_UI?.hydrate?.(resultsBox, state.historyContext);
  }



  function updateStandaloneLink() {
    if (!standaloneLink) return;
    const embedded = new URLSearchParams(window.location.search).get("embedded") === "1" || window.self !== window.top;
    standaloneLink.hidden = !embedded;
    try {
      const url = new URL(TGP ? "/TGP/MatchAnalyzer/" : "AnalyzeMatch.html", window.location.href);
      if (state.matchId) url.searchParams.set("match", state.matchId);
      const selectedTeam = teamEntries(state.rawMatch).find(([key]) => key === state.selectedTeamKey)?.[1];
      const selectedSlug = teamClubSlug(selectedTeam) || state.preferredClubSlug;
      if (selectedSlug) url.searchParams.set("club", selectedSlug);
      if (state.lockedClubScope) url.searchParams.set("scope", state.preferredClubSlug || "promote-to-king");
      standaloneLink.href = url.href;
    } catch (_) { standaloneLink.href = "AnalyzeMatch.html"; }
  }

  function updateAddressBar() {
    try {
      const url = new URL(window.location.href);
      if (state.matchId) url.searchParams.set("match", state.matchId);
      const selectedTeam = teamEntries(state.rawMatch).find(([key]) => key === state.selectedTeamKey)?.[1];
      const selectedSlug = teamClubSlug(selectedTeam);
      if (selectedSlug) url.searchParams.set("club", selectedSlug);
      else url.searchParams.delete("club");
      if (state.lockedClubScope) url.searchParams.set("scope", state.preferredClubSlug || "promote-to-king"); else url.searchParams.delete("scope");
      url.searchParams.delete("team");
      url.searchParams.delete("id");
      url.searchParams.delete("url");
      history.replaceState(null, "", url);
    } catch (_) {}
    updateStandaloneLink();
  }

  function selectPerspective(teamKey) {
    state.selectedTeamKey = teamKey;
    state.preferredClubSlug = teamClubSlug(
      teamEntries(state.rawMatch).find(([key]) => key === teamKey)?.[1]
    );
    state.analysis = analyzePerspective(state.rawMatch, teamKey);
    updateAddressBar();
    renderTeamSelector();
    renderAnalysis();
    void updateSelectedTeamLogo();
  }

  function openChartModal(chartType, triggerButton = null) {
    const analysis = state.analysis;
    if (!analysis?.details) return;
    state.lastChartTrigger = triggerButton;
    if (!analysis.startedCharts) {
    if (chartType === "cumulative") {
      chartModalTitle.innerHTML = `${escapeHTML(state.rawMatch?.name || "Match")} — cumulative players at or above rating${infoMarkHTML("Each point is the number of registered players rated at or above that 100-Elo threshold. Hover or tap a point for the exact total.", "Cumulative chart information")}`;
      chartModalBody.innerHTML = renderCumulativeRatingHTML(
        analysis.details.cumulativeRatingData,
        analysis.selectedName,
        analysis.otherName,
        { large: true }
      );
    } else {
      chartModalTitle.innerHTML = `${escapeHTML(state.rawMatch?.name || "Match")} — registered players by rating bracket${infoMarkHTML("Bars show registered players in each 100-Elo bracket. Solid bars are rating-eligible; translucent bars are outside the match rating window. Hover or tap a bar for the exact count.", "Rating bracket chart information")}`;
      chartModalBody.innerHTML = renderRatingHistogramHTML(
        analysis.details.ratingBracketHistogram,
        analysis.details.ratingStatistics,
        analysis.selectedName,
        analysis.otherName,
        { large: true }
      );
    }
    } else {
    const remaining = Boolean(analysis.startedCharts), d = analysis.startedCharts || analysis.details;
    const subject = remaining ? "players with unfinished games" : "registered players";
    if(chartType==="cumulative"){
      chartModalTitle.textContent=`${state.rawMatch?.name || "Match"} — cumulative ${subject} at or above rating`;
      chartModalBody.innerHTML=renderCumulativeRatingHTML(d.cumulativeRatingData,analysis.selectedName,analysis.otherName,{large:true,remaining});
    }else{
      chartModalTitle.textContent=`${state.rawMatch?.name || "Match"} — ${subject} by rating bracket`;
      chartModalBody.innerHTML=renderRatingHistogramHTML(d.ratingBracketHistogram,d.ratingStatistics||{},analysis.selectedName,analysis.otherName,{large:true,remaining});
    }
    if(remaining){
      const rows=analysis.startedProjection.rows;
      const counts=[0,1].map(side=>{
        const players=new Map(rows.filter(r=>r.remaining).map(r=>[r.names[side],r.ratings[side]]));
        return `${[...players.values()].filter(Boolean).length}/${players.size}`;
      });
      chartModalBody.insertAdjacentHTML("afterbegin",`<div class="p2k-detail-line">Rating coverage: ${escapeHTML(analysis.selectedName)} ${counts[0]} · ${escapeHTML(analysis.otherName)} ${counts[1]}. Only usable ratings shown.</div>`);
    }
    }
    chartModal.hidden = false;
    chartModal.setAttribute("aria-hidden", "false");
    chartModalClose.focus();
  }

  function closeChartModal() {
    if (chartModal.hidden) return;
    chartModal.hidden = true;
    chartModal.setAttribute("aria-hidden", "true");
    chartModalBody.innerHTML = "";
    state.lastChartTrigger?.focus();
    state.lastChartTrigger = null;
  }

  async function analyzeReference(reference, preferredClubReference = null) {
    if(state.ratingResumeActive)return;
    let matchId;
    try {
      matchId = parseMatchReference(reference);
    } catch (error) {
      setStatus(error.message, "error");
      window.CLUB_ANALYSIS_FAILURE_UI?.attach?.(statusText, [{
        error,
        phase: "Match reference",
        matchName: String(reference || "Invalid match reference")
      }], { title: "Open Match Analyzer failure" });
      resultsBox.innerHTML = `<div class="p2k-empty-prompt">${escapeHTML(error.message)}</div>`;
      teamSelector.hidden = true;
      return;
    }

    const matchApiUrl = `https://api.chess.com/pub/match/${encodeURIComponent(matchId)}`;
    state.matchId = matchId;
    state.preferredClubSlug = parseClubReference(preferredClubReference) || state.preferredClubSlug;
    state.startedMatchData = null;
    state.historyContext = null;
    state.logoRequestToken += 1;
    hideSelectedTeamLogo();
    analyzeButton.disabled = true;
    matchInput.disabled = true;
    teamSelector.hidden = true;
    resultsBox.innerHTML = "";
    if (TGP) window.P2K_TGP_TRACKING?.clear?.();
    setStatus(`Loading match ${matchId}…`, "working", 25);

    try {
      const acquired = await window.P2K_ONGOING_MATCH.retryDeferred(
        ()=>window.P2K_API_CLIENT.jsonDetailed(matchApiUrl, { cacheMode: "network-only", freshMatch: true, attempts: REQUEST_ATTEMPTS }),
        {onWait:()=>setStatus(`Match ${matchId}: waiting for the shared API rate controller…`,"working",25)}
      );
      const initialMatch = acquired.data;
      const historyContext = window.P2K_MATCH_HISTORY_UI?.createContext?.(matchId, acquired) || null;
      let rawMatch = initialMatch;

      const entries = teamEntries(rawMatch);
      if (entries.length !== 2) throw new Error("The Chess.com API response does not contain two analyzable teams.");
      state.rawMatch = rawMatch;
      const preferredKey = TGP
        ? teamEntries(rawMatch).find(([key, team]) =>
            [team?.["@id"], team?.url].some(value => {
              const url = String(value || "").trim();
              if (!url) return false;
              try {
                const parsed = new URL(url);
                return parsed.protocol === "https:" &&
                  ["api.chess.com", "www.chess.com", "chess.com"].includes(parsed.hostname) &&
                  /^\/(?:pub\/)?club\/the-golden-phoenix\/?$/i.test(parsed.pathname);
              } catch (_) { return false; }
            })
          )?.[0] || null
        : teamKeyForClub(rawMatch, state.preferredClubSlug);
      if (TGP && !preferredKey) throw new Error("This analyzer only accepts matches involving The Golden Phoenix.");
      if (isMatchInProgress(rawMatch)) {
        const model=window.P2K_ONGOING_MATCH;
        const data=model.build(rawMatch,matchId);
        setStatus(`Match ${matchId} is in progress. Checking ${data.needed.size} player ratings…`,"working",50);
        await model.hydrate(data,{api:window.P2K_API_CLIENT,fetchGreen:fetchOngoingGreenRatings,progress:(done,total,c)=>setStatus(`Match ${matchId}: ${c.current}/${total} current ratings; ${c.pending} pending, ${c.failed} failed, ${c.unavailable} unavailable…`,"working",50+45*(total?done/total:1))});
        state.startedMatchData=data;
      }
      state.selectedTeamKey = preferredKey || entries[0][0];
      state.preferredClubSlug = teamClubSlug(
        entries.find(([key]) => key === state.selectedTeamKey)?.[1]
      );
      state.historyContext = historyContext;
      state.analysis = analyzePerspective(rawMatch, state.selectedTeamKey);
      matchInput.value = matchId;
      updateAddressBar();
      renderTeamSelector();
      renderAnalysis();
      void updateSelectedTeamLogo();

      const missingClubText = preferredClubReference && !preferredKey
        ? ` The requested club was not one of the two match teams, so ${state.analysis.selectedName} was selected.`
        : "";
      const verified = Number(acquired.fetchedAt);
      const verifiedLabel = Number.isFinite(verified) && verified > 0 ? new Intl.DateTimeFormat("en-GB", {dateStyle:"medium",timeStyle:"long"}).format(new Date(verified)) : "unknown";
      const cachedFallback = acquired.cacheState === "STALE_IF_ERROR";
      const check = acquired.sourceCheck;
      const checkedAt = Number(check?.checkedAt);
      const checkedLabel = checkedAt > 0 ? new Intl.DateTimeFormat("en-GB",{dateStyle:"medium",timeStyle:"long"}).format(new Date(checkedAt)) : verifiedLabel;
      const age = check?.age != null && /^\d+$/.test(check.age) ? Number(check.age) : null;
      const originDate = Date.parse(check?.date || "");
      const originLabel = Number.isFinite(originDate) ? new Intl.DateTimeFormat("en-GB",{dateStyle:"medium",timeStyle:"long"}).format(new Date(originDate)) : null;
      const reason = acquired.warning ? [acquired.warning.category, acquired.warning.status>0?`HTTP ${acquired.warning.status}`:null,acquired.warning.code,acquired.warning.transport].filter(Boolean).join(" · ") : "unknown reason";
      const validators = check ? [check.etag?`ETag ${check.etag}`:null,check.lastModified?`Last-Modified ${check.lastModified}`:null].filter(Boolean).join(", ") : "";
      const qualityNote = check?.freshness==="aged"
        ? " Chess.com returned an aged representation. Lineups may have changed; not recorded as fresh history."
        : check?.freshness!=="recent" ? " Upstream freshness could not be established; not recorded as fresh history." : " Upstream update time is not guaranteed.";
      const freshnessNote = cachedFallback
        ? ` Showing previously cached match data because the live refresh failed (${reason}; ${acquired.attempts} attempt(s)). Last cached verification: ${verifiedLabel}.`
        : ` API ${check?.status===304?"revalidated unchanged":"response received"}: ${checkedLabel}${check ? ` (${check.route}, HTTP ${check.status}${age !== null ? `, upstream cache age ${age}s` : ""}${originLabel ? `, upstream Date ${originLabel}` : ""}${validators?`, ${validators}`:""})` : ""}.${qualityNote}`;
      const boardText = state.startedMatchData
        ? ` ${state.startedMatchData.boards.length} paired boards from the match response; ${state.startedMatchData.needed.size} players with unfinished games.`
        : "";
      setStatus(`Match ${matchId} loaded.${boardText}${TGP ? " Analysis from The Golden Phoenix perspective." : missingClubText + " Select either team to change the analysis perspective."}${freshnessNote}`, cachedFallback || check?.freshness!=="recent" ? "working" : "success", 100);
      if (TGP) void window.P2K_TGP_TRACKING?.refresh?.(matchId, rawMatch);
      document.title = `${rawMatch?.name || `Match ${matchId}`} — Open Match Analyzer`;
    } catch (error) {
      console.error(error);
      const message = (error?.status === 404 || error?.category === "not-found")
        ? `Match ${matchId} was not found in the Chess.com public API.`
        : `Unable to analyze match ${matchId}: ${error?.message || error}`;
      setStatus(message, "error");
      window.CLUB_ANALYSIS_FAILURE_UI?.attach?.(statusText, [{
        error,
        apiUrl: error?.url || matchApiUrl,
        matchId,
        phase: "Match analysis",
        matchName: `Match ${matchId}`
      }], { title: "Open Match Analyzer failure" });
      resultsBox.innerHTML = `<div class="p2k-empty-prompt">${escapeHTML(message)}</div>`;
      teamSelector.hidden = true;
      state.rawMatch = null;
      state.startedMatchData = null;
      state.historyContext = null;
      state.analysis = null;
      state.logoRequestToken += 1;
      hideSelectedTeamLogo();
    } finally {
      analyzeButton.disabled = false;
      matchInput.disabled = false;
    }
  }

  matchForm.addEventListener("submit", event => {
    event.preventDefault();
    analyzeReference(matchInput.value, state.preferredClubSlug);
  });

  teamChoices.addEventListener("change", event => {
    const input = event.target.closest('input[name="p2kSelectedTeam"]');
    if (input) selectPerspective(input.value);
  });

  async function resumeOngoingRatings(){
    const data=state.startedMatchData;
    if(!data||state.ratingResumeActive||analyzeButton.disabled)return;
    state.ratingResumeActive=true;
    analyzeButton.disabled=true;matchInput.disabled=true;
    const saved={text:statusText.textContent,type:statusBox.classList.contains("p2k-success")?"success":"working"};
    renderAnalysis();
    try{
      await window.P2K_ONGOING_MATCH.hydrate(data,{api:window.P2K_API_CLIENT,fetchGreen:fetchOngoingGreenRatings,
        progress:(done,total,c)=>setStatus(`Match ${state.matchId}: ${c.current}/${total} current ratings; ${c.pending} pending, ${c.failed} failed, ${c.unavailable} unavailable…`,"working",100*(total?done/total:1))});
    }finally{
      state.ratingResumeActive=false;
      analyzeButton.disabled=false;matchInput.disabled=false;
      state.analysis=analyzePerspective(state.rawMatch,state.selectedTeamKey);
      renderAnalysis();
      setStatus(saved.text,saved.type,100);
    }
  }
  resultsBox.addEventListener("click", event => {
    if(event.target.closest("[data-rating-resume]")){void resumeOngoingRatings();return;}
    const button = event.target.closest(".p2k-chart-expand");
    if (button) openChartModal(button.dataset.chartType || "distribution", button);
  });

  chartModalClose.addEventListener("click", closeChartModal);
  chartModal.addEventListener("click", event => {
    if (event.target === chartModal) closeChartModal();
  });
  document.addEventListener("keydown", event => {
    if (event.key === "Escape") closeChartModal();
  });

  updateStandaloneLink();
  const parameters = new URLSearchParams(window.location.search);
  const initialReference = parameters.get("match") || parameters.get("id") || parameters.get("url");
  const initialClubReference = parameters.get("club") || parameters.get("team") || "";
  const lockedScopeReference = parameters.get("scope") || "";
  state.lockedClubScope = Boolean(TGP) || Boolean(parseClubReference(lockedScopeReference));
  state.preferredClubSlug = TGP?.clubSlug || parseClubReference(lockedScopeReference) || parseClubReference(initialClubReference);
  if (initialReference) {
    matchInput.value = initialReference;
    analyzeReference(initialReference, TGP?.clubSlug || initialClubReference);
  } else {
    matchInput.focus();
  }
})();
