/* Shared Upcoming Matches and embedded single-match analysis core. */
(async () => {
  "use strict";
  if (window.P2K_ADMIN_ACCESS_READY && !(await window.P2K_ADMIN_ACCESS_READY)) return;

  const MODE = Object.freeze({
    embeddedSingleMatch: false,
    includeCopy: true,
    includeStartInRecruitText: false,
    ...(window.P2K_UPCOMING_MODE || {})
  });

  const CLUB_ID = window.P2K_SITE_CONFIG?.clubSlug || "promote-to-king";
  const MATCH_LIST_URL = `https://api.chess.com/pub/club/${CLUB_ID}/matches`;
  const PAGE_SIZE = 5;
  const REQUEST_ATTEMPTS = window.P2K_SITE_CONFIG?.api?.defaultAttempts || 3;
    const LEAGUE_ACRONYMS = [...(window.P2K_SITE_CONFIG?.leagueAcronyms || ["1WL", "TCMAC", "KOTML", "TMCL", "WKCL", "PCL", "CW"])];
  const SIGNIFICANT_P2K_LINEUP_ADVANTAGE = 100;
  const LEAGUE_MINIMUM_WIN_PROBABILITY = .65;
  const FRIENDLY_RELIABILITY_RATING = 1200;
  const FRIENDLY_TOP_HALF_ENTRY_CUSHION = 50;
  const RECRUITMENT_FINALIST_LIMIT = 32;

  const root = document.getElementById("p2kUpcomingAnalyzer");
  const analyzeButton = document.getElementById("p2kAnalyzeButton");
  const statusBox = document.getElementById("p2kStatus");
  const statusText = document.getElementById("p2kStatusText");
  const progressTrack = document.getElementById("p2kProgressTrack");
  const progressBar = document.getElementById("p2kProgressBar");
  const processingActions = document.getElementById("p2kProcessingActions");
  const cancelButton = document.getElementById("p2kCancelButton");
  const resultsBox = document.getElementById("p2kResults");
  const recruitmentRecap = document.getElementById("p2kRecruitmentRecap");
  const searchToolbar = document.getElementById("p2kSearchToolbar");
  const matchSearchInput = document.getElementById("p2kMatchSearch");
  const clearSearchButton = document.getElementById("p2kClearSearch");
  const upcomingMatchesTab = document.getElementById("p2kUpcomingMatchesTab");
  const upcomingPlayersTab = document.getElementById("p2kUpcomingPlayersTab");
  const upcomingMatchesPanel = document.getElementById("p2kUpcomingMatchesPanel");
  const upcomingPlayersPanel = document.getElementById("p2kUpcomingPlayersPanel");
  const playerSummary = document.getElementById("p2kPlayerSummary");
  const playerResults = document.getElementById("p2kPlayerResults");
  const playerSearchInput = document.getElementById("p2kPlayerSearch");
  const clearPlayerSearchButton = document.getElementById("p2kClearPlayerSearch");
  const playerSortSelect = document.getElementById("p2kPlayerSort");
  const chartModal = document.getElementById("p2kChartModal");
  const chartModalTitle = document.getElementById("p2kChartModalTitle");
  const chartModalBody = document.getElementById("p2kChartModalBody");
  const chartModalClose = document.getElementById("p2kChartModalClose");
  const copyChoiceModal = document.getElementById("p2kCopyChoiceModal");
  const copyChoiceTitle = document.getElementById("p2kCopyChoiceTitle");
  const copyChoiceClose = document.getElementById("p2kCopyChoiceClose");
  const copyFormattedButton = document.getElementById("p2kCopyFormatted");
  const copyPlainTextButton = document.getElementById("p2kCopyPlainText");
  const copyHTMLSourceButton = document.getElementById("p2kCopyHTMLSource");
  const copyModal = document.getElementById("p2kCopyModal");
  const copyModalClose = document.getElementById("p2kCopyModalClose");
  const copyModalCloseBottom = document.getElementById("p2kCopyModalCloseBottom");
  const copyManualText = document.getElementById("p2kCopyManualText");
  const copyModalTitle = document.getElementById("p2kCopyModalTitle");
  let pendingCopyPayload = null;
  const copySelectAll = document.getElementById("p2kCopySelectAll");
  let lastChartModalTrigger = null;
  let activeAnalysis = null;

  /*
   * This is the in-memory cache. Once all @id URLs have been processed,
   * changing a radio button only filters/sorts this array and makes no API call.
   */
  const state = {
    processed: false,
    processing: false,
    matches: [],
    failedCount: 0,
    failedReferences: [],
    pendingReferences: [],
    historyContext: null,
    failedDetails: [],
    registrationIndexFallback: false,
    playerSortMode: "registrations-desc",
    visibleCount: PAGE_SIZE,
    expandedDetails: new Set(),
    recruitmentRecapExpanded: false,
    upcomingSection: "matches"
  };

  function escapeHTML(value) {
    return String(value ?? "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;")
      .replace(/'/g, "&#039;");
  }

  class CancellationError extends Error {
    constructor(message = "Processing cancelled by the user.") {
      super(message);
      this.name = "CancellationError";
    }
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

  function allowScreenUpdate() {
    return new Promise(resolve => {
      window.requestAnimationFrame(() => window.requestAnimationFrame(resolve));
    });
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
      const safeProgress = Math.max(0, Math.min(100, progress));
      progressTrack.style.display = "block";
      progressBar.style.width = `${safeProgress}%`;
    }
  }

  function showCancelButton() {
    processingActions.style.display = "flex";
    cancelButton.disabled = false;
    cancelButton.dataset.p2kAction = "cancel";
    cancelButton.textContent = "Cancel";
    cancelButton.title = "Cancel processing while retaining completed results";
  }

  function showRetryFailedButton() {
    processingActions.style.display = "flex";
    cancelButton.disabled = false;
    cancelButton.dataset.p2kAction = "retry-failed";
    cancelButton.textContent = state.pendingReferences.length ? "Resume pending / retry" : "Retry failed";
    cancelButton.title = "Resume pending or failed match detail requests only";
  }

  function hideCancelButton() {
    processingActions.style.display = "none";
    cancelButton.disabled = false;
    delete cancelButton.dataset.p2kAction;
    cancelButton.textContent = "Cancel";
    cancelButton.title = "Cancel processing";
  }

  async function loadJSON(url, signal = null, options = {}) {
    if (signal?.aborted) throw new CancellationError();
    if (!window.P2K_API_CLIENT) throw new Error("P2K_API_CLIENT is not loaded.");
    try {
      const acquired = await window.P2K_API_CLIENT.jsonDetailed(url, {
        signal,
        attempts: REQUEST_ATTEMPTS,
        timeoutMs: options.timeoutMs,
        cacheMode: options.networkOnly === true ? "network-only" : "default",
        priority: options.priority
      });
      if (url === MATCH_LIST_URL && acquired.cacheState === "STALE_IF_ERROR") state.registrationIndexFallback = true;
      return acquired.data;
    } catch (error) {
      if (signal?.aborted || error?.category === "cancelled") throw new CancellationError();
      throw error;
    }
  }

  function selectedValue(name, fallback) {
    return root.querySelector(`input[name="${name}"]:checked`)?.value || fallback;
  }


  function normalizedSearchText(value) {
    return String(value || "")
      .normalize("NFD")
      .replace(/[\u0300-\u036f]/g, "")
      .toLowerCase()
      .trim();
  }

  function findP2KTeam(match) {
    return Object.values(match?.teams || {}).find(team => {
      const apiURL = String(team?.["@id"] || "").toLowerCase();
      const webURL = String(team?.url || "").toLowerCase();
      return apiURL.includes(`/club/${CLUB_ID}`) || webURL.includes(`/club/${CLUB_ID}`);
    }) || null;
  }

  function findOpponentTeam(match, p2kTeam) {
    return Object.values(match?.teams || {}).find(team => team !== p2kTeam) || null;
  }

  function numericSetting(value, fallback) {
    if (value === undefined || value === null || value === "") return fallback;
    const parsed = Number(value);
    return Number.isFinite(parsed) ? parsed : fallback;
  }

  function ratingBounds(match) {
    return {
      minimum: Math.max(0, numericSetting(match?.settings?.min_rating, 0)),
      maximum: (() => { const n = numericSetting(match?.settings?.max_rating, Infinity); return n > 0 ? n : Infinity; })()
    };
  }

  function minimumTeamPlayers(match) {
    const value = Number(match?.settings?.min_team_players);
    return Number.isFinite(value) && value > 0 ? Math.floor(value) : 0;
  }

  function maximumTeamPlayers(match) {
    const value = Number(match?.settings?.max_team_players);
    return Number.isFinite(value) && value > 0
      ? Math.floor(value)
      : Number.POSITIVE_INFINITY;
  }

  function players(team) {
    return Array.isArray(team?.players) ? team.players : [];
  }

  function ratedPlayers(team, bounds = null) {
    return players(team)
      .map(player => {
        const rating = Number(player?.rating);
        if (!Number.isFinite(rating)) return null;
        if (bounds && (rating < bounds.minimum || rating > bounds.maximum)) return null;
        return {
          username: String(player?.username || ""),
          rating
        };
      })
      .filter(Boolean)
      .sort((a, b) => b.rating - a.rating || a.username.localeCompare(b.username));
  }

  function selectedLineupRatings(team, maxPlayers, bounds = null) {
    const ratings = ratedPlayers(team, bounds).map(player => player.rating);
    return Number.isFinite(maxPlayers) ? ratings.slice(0, maxPlayers) : ratings;
  }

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

  function eloExpectedScore(rating1, rating2) {
    return 1 / (1 + Math.pow(10, (rating2 - rating1) / 400));
  }

  function matchOutcomeProbabilities(boardExpectedScores) {
    /*
     * Elo gives an expected score E between 0 and 1. To preserve that
     * expectation while allowing a game to score 0, 0.5 or 1, model each
     * game as two independent half-point trials with probability E.
     * Each board contains two games, hence four half-point trials.
     */
    let distribution = [1];

    boardExpectedScores.forEach(expectedScore => {
      for (let trial = 0; trial < 4; trial += 1) {
        const next = new Array(distribution.length + 1).fill(0);

        for (let units = 0; units < distribution.length; units += 1) {
          next[units] += distribution[units] * (1 - expectedScore);
          next[units + 1] += distribution[units] * expectedScore;
        }

        distribution = next;
      }
    });

    const drawThresholdUnits = boardExpectedScores.length * 2;
    let p2kWin = 0;
    let draw = 0;
    let opponentWin = 0;

    const expectedHalfPointUnits = boardExpectedScores.reduce(
      (sum, expectedScore) => sum + 4 * expectedScore,
      0
    );
    let mostLikelyHalfPointUnits = 0;
    let mostLikelyProbability = -1;

    distribution.forEach((probability, halfPointUnits) => {
      if (halfPointUnits > drawThresholdUnits) p2kWin += probability;
      else if (halfPointUnits < drawThresholdUnits) opponentWin += probability;
      else draw += probability;

      const isMoreLikely = probability > mostLikelyProbability + Number.EPSILON;
      const isEquivalentAndCloser =
        Math.abs(probability - mostLikelyProbability) <= Number.EPSILON &&
        Math.abs(halfPointUnits - expectedHalfPointUnits) <
          Math.abs(mostLikelyHalfPointUnits - expectedHalfPointUnits);

      if (isMoreLikely || isEquivalentAndCloser) {
        mostLikelyProbability = probability;
        mostLikelyHalfPointUnits = halfPointUnits;
      }
    });

    return {
      p2kWin,
      opponentWin,
      draw,
      mostLikelyHalfPointUnits
    };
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
    const p2kRatingEligibleRatings = ratedPlayers(p2kTeam, bounds).map(player => player.rating);
    const opponentRatingEligibleRatings = ratedPlayers(opponentTeam, bounds).map(player => player.rating);

    /*
     * The eligible strength must represent the lineup that can actually be
     * paired. Apply the rating window, cap by max_team_players when present,
     * then use the same number of boards for both teams.
     */
    const configuredBoardLimit = Number.isFinite(maxPlayers)
      ? maxPlayers
      : Number.POSITIVE_INFINITY;
    const boardCount = Math.min(
      configuredBoardLimit,
      p2kRatingEligibleRatings.length,
      opponentRatingEligibleRatings.length
    );
    const p2kEligibleRatings = p2kRatingEligibleRatings.slice(0, boardCount);
    const opponentEligibleRatings = opponentRatingEligibleRatings.slice(0, boardCount);
    const p2kEligibleStrength = sumRatings(p2kEligibleRatings);
    const opponentEligibleStrength = sumRatings(opponentEligibleRatings);

    const boardAdvantages = {
      overall: { team1: 0, team2: 0 },
      under50: { team1: 0, team2: 0 },
      from50To100: { team1: 0, team2: 0 },
      over100: { team1: 0, team2: 0 }
    };

    const boardExpectedScores = [];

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

      boardExpectedScores.push(eloExpectedScore(rating1, rating2));
    }

    const totalAvailablePoints = boardCount * 2;
    const outcomeProbabilities = matchOutcomeProbabilities(boardExpectedScores);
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


  function reliabilityAdjustedFriendlyRating(rating) {
    const numericRating = Number(rating);
    if (!Number.isFinite(numericRating)) return 0;
    if (numericRating >= FRIENDLY_RELIABILITY_RATING) return numericRating;

    /*
     * Ratings below 1200 are treated conservatively for friendly-match
     * recruitment planning because those registrations are less stable.
     * This affects only the internal recommendation model, never displayed Elo.
     */
    const shortfall = FRIENDLY_RELIABILITY_RATING - numericRating;
    return numericRating - 25 - (shortfall * .25);
  }

  function compareRecruitmentLineupsCheap(p2kRatings, opponentRatings, maxPlayers) {
    const cappedP2K = Number.isFinite(maxPlayers) ? p2kRatings.slice(0, maxPlayers) : p2kRatings;
    const cappedOpponent = Number.isFinite(maxPlayers) ? opponentRatings.slice(0, maxPlayers) : opponentRatings;
    const boardCount = Math.min(cappedP2K.length, cappedOpponent.length);
    const topHalfBoardCount = Math.ceil(boardCount / 2);
    let p2kAdvantageBoards = 0;
    let opponentAdvantageBoards = 0;
    let tiedBoards = 0;
    let ratingDelta = 0;
    let reliabilityAdjustedDelta = 0;
    let topHalfRatingDelta = 0;
    let expectedScoreTotal = 0;

    for (let board = 0; board < boardCount; board += 1) {
      const difference = cappedP2K[board] - cappedOpponent[board];
      ratingDelta += difference;
      reliabilityAdjustedDelta +=
        reliabilityAdjustedFriendlyRating(cappedP2K[board]) -
        reliabilityAdjustedFriendlyRating(cappedOpponent[board]);
      if (board < topHalfBoardCount) topHalfRatingDelta += difference;
      if (difference > 0) p2kAdvantageBoards += 1;
      else if (difference < 0) opponentAdvantageBoards += 1;
      else tiedBoards += 1;
      expectedScoreTotal += eloExpectedScore(cappedP2K[board], cappedOpponent[board]);
    }

    return {
      boardCount,
      topHalfBoardCount,
      p2kAdvantageBoards,
      opponentAdvantageBoards,
      tiedBoards,
      netBoardAdvantage: p2kAdvantageBoards - opponentAdvantageBoards,
      averageRatingDifference: boardCount > 0 ? ratingDelta / boardCount : 0,
      reliabilityAdjustedAverageDifference: boardCount > 0 ? reliabilityAdjustedDelta / boardCount : 0,
      topHalfAverageRatingDifference: topHalfBoardCount > 0 ? topHalfRatingDelta / topHalfBoardCount : 0,
      expectedScoreShare: boardCount > 0 ? expectedScoreTotal / boardCount : .5
    };
  }

  function compareRecruitmentLineups(p2kRatings, opponentRatings, maxPlayers) {
    const cheap = compareRecruitmentLineupsCheap(p2kRatings, opponentRatings, maxPlayers);
    const cappedP2K = Number.isFinite(maxPlayers) ? p2kRatings.slice(0, maxPlayers) : p2kRatings;
    const cappedOpponent = Number.isFinite(maxPlayers) ? opponentRatings.slice(0, maxPlayers) : opponentRatings;
    const boardExpectedScores = [];
    for (let board = 0; board < cheap.boardCount; board += 1) {
      boardExpectedScores.push(eloExpectedScore(cappedP2K[board], cappedOpponent[board]));
    }
    const outcomeProbabilities = boardExpectedScores.length > 0
      ? matchOutcomeProbabilities(boardExpectedScores)
      : { p2kWin: 0, opponentWin: 0, draw: 1 };
    return {
      ...cheap,
      p2kWinProbability: outcomeProbabilities.p2kWin,
      opponentWinProbability: outcomeProbabilities.opponentWin,
      drawProbability: outcomeProbabilities.draw
    };
  }

  function expectedScoreShare(p2kRatings, opponentRatings, maxPlayers) {
    return compareRecruitmentLineupsCheap(p2kRatings, opponentRatings, maxPlayers).expectedScoreShare;
  }

  function recruitmentTargetTier(comparison, targetBoardCount, isLeagueMatch, scoreShare = null, current = null, currentShare = .5) {
    if (!comparison || comparison.boardCount < targetBoardCount) return 0;
    const expectedShare = Number.isFinite(scoreShare) ? scoreShare : .5;

    if (isLeagueMatch) {
      if (
        comparison.p2kWinProbability >= LEAGUE_MINIMUM_WIN_PROBABILITY &&
        expectedShare >= .55 &&
        comparison.p2kAdvantageBoards > comparison.opponentAdvantageBoards
      ) return 4;

      if (
        comparison.p2kWinProbability >= .55 &&
        expectedShare >= .525 &&
        comparison.netBoardAdvantage >= 0
      ) return 3;

      if (
        expectedShare >= .5 &&
        comparison.p2kWinProbability >= comparison.opponentWinProbability
      ) return 2;
    } else if (
      expectedShare >= .5 &&
      comparison.p2kWinProbability >= comparison.opponentWinProbability
    ) {
      return 4;
    }

    if (
      current &&
      (
        expectedShare > currentShare + .002 ||
        comparison.p2kWinProbability > current.p2kWinProbability + .01 ||
        comparison.netBoardAdvantage > current.netBoardAdvantage
      )
    ) return 1;

    return 0;
  }

  function recruitmentTargetReached(comparison, targetBoardCount, isLeagueMatch, scoreShare = null) {
    return recruitmentTargetTier(comparison, targetBoardCount, isLeagueMatch, scoreShare) >= 4;
  }

  function cheapRecruitmentTargetTier(comparison, targetBoardCount, isLeagueMatch, current = null, currentShare = .5) {
    if (!comparison || comparison.boardCount < targetBoardCount) return 0;
    const expectedShare = comparison.expectedScoreShare;
    if (isLeagueMatch) {
      if (expectedShare >= .55 && comparison.p2kAdvantageBoards > comparison.opponentAdvantageBoards) return 4;
      if (expectedShare >= .525 && comparison.netBoardAdvantage >= 0) return 3;
      if (expectedShare >= .5) return 2;
    } else if (expectedShare >= .5) {
      return 4;
    }
    if (current && (expectedShare > currentShare + .002 || comparison.netBoardAdvantage > current.netBoardAdvantage)) return 1;
    return 0;
  }

  function recruitmentBuckets(bounds) {
    const minimum = Math.max(0, Number(bounds?.minimum) || 0);
    const maximum = Number.isFinite(bounds?.maximum) ? Number(bounds.maximum) : Number.POSITIVE_INFINITY;
    const definitions = [
      { rep: 800, lower: null, upper: 800, cost: 1.0 },
      { rep: 900, lower: 800, upper: 1000, cost: 1.1 },
      { rep: 1100, lower: 1000, upper: 1200, cost: 1.25 },
      { rep: 1300, lower: 1200, upper: 1400, cost: 1.5 },
      { rep: 1500, lower: 1400, upper: 1600, cost: 1.9 },
      { rep: 1700, lower: 1600, upper: 1800, cost: 2.7 },
      { rep: 1900, lower: 1800, upper: 2000, cost: 4.5 },
      { rep: 2000, lower: 2000, upper: null, cost: 9.0 }
    ];

    return definitions
      .filter(bucket => {
        const bucketMinimum = bucket.lower === null ? 0 : bucket.lower;
        const bucketMaximum = bucket.upper === null ? Number.POSITIVE_INFINITY : bucket.upper;
        return bucketMaximum >= minimum && bucketMinimum <= maximum;
      })
      .map(bucket => ({
        ...bucket,
        lower: bucket.lower === null && minimum === 0 ? null : Math.max(minimum, bucket.lower ?? 0),
        upper: bucket.upper === null && !Number.isFinite(maximum) ? null : Math.min(maximum, bucket.upper ?? Infinity),
        rep: Math.max(minimum, Math.min(maximum, bucket.rep))
      })).filter(bucket => bucket.lower === null || bucket.upper === null || bucket.lower <= bucket.upper);
  }

  function portfolioCandidates(count, buckets) {
    const portfolios = [];
    for (const bucket of buckets) {
      portfolios.push({
        ratings: Array.from({ length: count }, () => bucket.rep),
        buckets: [bucket],
        cost: count * bucket.cost
      });
    }

    for (let lowerIndex = 0; lowerIndex < buckets.length; lowerIndex += 1) {
      for (let upperIndex = lowerIndex + 1; upperIndex < buckets.length; upperIndex += 1) {
        const lowerBucket = buckets[lowerIndex];
        const upperBucket = buckets[upperIndex];
        for (let upperCount = 1; upperCount < count; upperCount += 1) {
          const lowerCount = count - upperCount;
          portfolios.push({
            ratings: [
              ...Array.from({ length: lowerCount }, () => lowerBucket.rep),
              ...Array.from({ length: upperCount }, () => upperBucket.rep)
            ],
            buckets: [lowerBucket, upperBucket],
            cost: lowerCount * lowerBucket.cost + upperCount * upperBucket.cost
          });
        }
      }
    }
    return portfolios;
  }

  function portfolioDisplayBounds(portfolio) {
    const buckets = Array.isArray(portfolio?.buckets) ? portfolio.buckets : [];
    if (!buckets.length) return { lower: null, upper: null };
    let lower = Number.POSITIVE_INFINITY;
    let upper = Number.NEGATIVE_INFINITY;
    let openLow = false;
    let openHigh = false;
    for (const bucket of buckets) {
      if (bucket.lower === null) openLow = true;
      else lower = Math.min(lower, bucket.lower);
      if (bucket.upper === null) openHigh = true;
      else upper = Math.max(upper, bucket.upper);
    }
    return {
      lower: openLow ? null : (Number.isFinite(lower) ? lower : null),
      upper: openHigh ? null : (Number.isFinite(upper) ? upper : null)
    };
  }

  function keepRecruitmentFinalist(list, candidate) {
    list.push(candidate);
    list.sort((a, b) => a.practicalScore - b.practicalScore || a.recruitCount - b.recruitCount);
    if (list.length > RECRUITMENT_FINALIST_LIMIT) list.length = RECRUITMENT_FINALIST_LIMIT;
  }

  function exactRecruitmentCandidate(candidate, comparisonOpponentRatings, maxPlayers, targetBoardCount, isLeagueMatch, current, currentExpectedShare) {
    const projected = compareRecruitmentLineups(candidate.projectedRatings, comparisonOpponentRatings, maxPlayers);
    const expectedShare = candidate.cheap.expectedScoreShare;
    const tier = recruitmentTargetTier(projected, targetBoardCount, isLeagueMatch, expectedShare, current, currentExpectedShare);
    const quality =
      ((expectedShare - currentExpectedShare) * 100) +
      ((projected.p2kWinProbability - current.p2kWinProbability) * 12) +
      ((projected.netBoardAdvantage - current.netBoardAdvantage) * .2);
    return {
      ...candidate,
      projected,
      expectedShare,
      tier,
      quality,
      practicalScore: candidate.cost + (candidate.recruitCount * .08) - (quality * .12)
    };
  }

  function targetLabelForTier(isLeagueMatch, tier, targetBoardCount) {
    if (!isLeagueMatch) {
      return tier >= 4
        ? `at least ${targetBoardCount} eligible players, no player-count deficit, and a balanced or advantageous projected lineup`
        : `at least ${targetBoardCount} eligible players, no player-count deficit, and the strongest practical move toward balance`;
    }

    if (tier >= 4) {
      return `at least ${targetBoardCount} eligible players, no player-count deficit, and a decisive projected advantage (at least 55% expected score and 65% match-win probability)`;
    }
    if (tier === 3) {
      return `at least ${targetBoardCount} eligible players, no player-count deficit, and a clear projected advantage (at least 52.5% expected score and 55% match-win probability)`;
    }
    if (tier === 2) {
      return `at least ${targetBoardCount} eligible players, no player-count deficit, and a smaller projected advantage or balance`;
    }
    return `at least ${targetBoardCount} eligible players, no player-count deficit, and the strongest practical lineup improvement`;
  }

  function buildRecruitmentRecommendation(match, p2kTeam, opponentTeam, bounds, maxPlayers, minPlayers, isLeagueMatch) {
    const p2kRatings = ratedPlayers(p2kTeam, bounds).map(player => player.rating);
    const opponentRatings = ratedPlayers(opponentTeam, bounds).map(player => player.rating);
    const mandatoryMinimumPlayers = Math.max(0, Number.isFinite(Number(minPlayers)) ? Math.floor(Number(minPlayers)) : 0);
    const cappedMandatoryMinimum = Number.isFinite(maxPlayers)
      ? Math.min(maxPlayers, mandatoryMinimumPlayers)
      : mandatoryMinimumPlayers;
    const opponentCapacity = Number.isFinite(maxPlayers)
      ? Math.min(maxPlayers, opponentRatings.length)
      : opponentRatings.length;
    const targetBoardCount = Number.isFinite(maxPlayers)
      ? Math.min(maxPlayers, Math.max(cappedMandatoryMinimum, opponentCapacity))
      : Math.max(cappedMandatoryMinimum, opponentCapacity);

    const opponentProjection = (() => {
      if (opponentRatings.length >= targetBoardCount) {
        return { ratings: [...opponentRatings], addedPlayers: 0, assumedRating: null };
      }
      const currentRatings = [...opponentRatings].sort((x, y) => y - x);
      const fallback = Math.max(
        bounds.minimum,
        Math.min(Number.isFinite(bounds.maximum) ? bounds.maximum : FRIENDLY_RELIABILITY_RATING, FRIENDLY_RELIABILITY_RATING)
      );
      const average = currentRatings.length
        ? currentRatings.reduce((sum, rating) => sum + rating, 0) / currentRatings.length
        : fallback;
      const median = currentRatings.length
        ? currentRatings[Math.floor(currentRatings.length / 2)]
        : fallback;
      const assumedRating = Math.max(
        bounds.minimum,
        Math.min(
          Number.isFinite(bounds.maximum) ? bounds.maximum : 2000,
          Math.ceil(Math.max(average, median) / 100) * 100
        )
      );
      return {
        ratings: [
          ...currentRatings,
          ...Array.from({ length: targetBoardCount - currentRatings.length }, () => assumedRating)
        ].sort((x, y) => y - x),
        addedPlayers: targetBoardCount - currentRatings.length,
        assumedRating
      };
    })();

    const comparisonOpponentRatings = opponentProjection.ratings;
    const current = compareRecruitmentLineups(p2kRatings, comparisonOpponentRatings, maxPlayers);
    const currentExpectedShare = expectedScoreShare(p2kRatings, comparisonOpponentRatings, maxPlayers);
    const missingForFullComparison = Math.max(0, targetBoardCount - p2kRatings.length);
    const primaryTargetLabel = targetLabelForTier(isLeagueMatch, 4, targetBoardCount);
    const opponentProjectionDetail = opponentProjection.addedPlayers > 0
      ? ` The opponent projection includes ${opponentProjection.addedPlayers} additional player${opponentProjection.addedPlayers === 1 ? "" : "s"} at approximately ${opponentProjection.assumedRating} so both sides are evaluated at the minimum viable board count.`
      : "";

    if (p2kTeam?.locked === true) {
      return { actionable: false, needsRecruitment: false, isLeagueMatch, targetBoardCount, current, targetLabel: primaryTargetLabel, summary: "Recruitment is unavailable because the P2K team is locked.", detail: "The recommendation is informational only; registrations can no longer be added." };
    }
    if (targetBoardCount === 0) {
      return { actionable: false, needsRecruitment: false, isLeagueMatch, targetBoardCount, current, targetLabel: primaryTargetLabel, summary: "No recruitment recommendation is available yet.", detail: "There is no usable lineup to compare." };
    }
    if (
      missingForFullComparison === 0 &&
      recruitmentTargetTier(current, targetBoardCount, isLeagueMatch, currentExpectedShare) >= 4
    ) {
      return {
        actionable: true,
        needsRecruitment: false,
        isLeagueMatch,
        targetBoardCount,
        current,
        targetLabel: primaryTargetLabel,
        summary: "No recruitment needed: the target lineup balance is already reached.",
        detail: `Current board balance: P2K ${current.p2kAdvantageBoards}, opponent ${current.opponentAdvantageBoards}, ${current.tiedBoards} tied across ${current.boardCount} paired boards.` + opponentProjectionDetail
      };
    }

    const buckets = recruitmentBuckets(bounds);
    if (!buckets.length) return { actionable: false, needsRecruitment: false, feasible: false, isLeagueMatch, targetBoardCount, current, summary: "Invalid match rating limits.", detail: "No eligible recruitment portfolio can be modeled." };
    const maximumRecruitCount = Math.max(
      missingForFullComparison,
      Math.min(Math.max(1, targetBoardCount), 24)
    );
    const finalists = { 4: [], 3: [], 2: [], 1: [] };
    let bestAny = null;

    for (
      let recruitCount = Math.max(1, missingForFullComparison);
      recruitCount <= maximumRecruitCount;
      recruitCount += 1
    ) {
      for (const portfolio of portfolioCandidates(recruitCount, buckets)) {
        const projectedRatings = [...p2kRatings, ...portfolio.ratings].sort((x, y) => y - x);
        if (projectedRatings.length < cappedMandatoryMinimum || projectedRatings.length < targetBoardCount) continue;

        /*
         * Candidate exploration deliberately avoids the O(boards²) exact
         * match-outcome distribution. Thousands of portfolios receive only
         * cheap board/Elo scoring; exact probabilities are reserved for a
         * bounded finalist set below.
         */
        const cheap = compareRecruitmentLineupsCheap(projectedRatings, comparisonOpponentRatings, maxPlayers);
        const tier = cheapRecruitmentTargetTier(
          cheap,
          targetBoardCount,
          isLeagueMatch,
          current,
          currentExpectedShare
        );
        const quality =
          ((cheap.expectedScoreShare - currentExpectedShare) * 100) +
          ((cheap.netBoardAdvantage - current.netBoardAdvantage) * .2);
        const practicalScore = portfolio.cost + (recruitCount * .08) - (quality * .12);
        const candidate = {
          ...portfolio,
          recruitCount,
          projectedRatings,
          cheap,
          quality,
          practicalScore
        };

        if (tier > 0) keepRecruitmentFinalist(finalists[tier], candidate);
        if (
          !bestAny ||
          quality > bestAny.quality + 1e-9 ||
          (
            Math.abs(quality - bestAny.quality) <= 1e-9 &&
            practicalScore < bestAny.practicalScore
          )
        ) {
          bestAny = candidate;
        }
      }
    }

    const tierOrder = isLeagueMatch ? [4, 3, 2, 1] : [4, 1];
    let best = null;
    let targetTier = 0;
    for (const wantedTier of tierOrder) {
      for (const candidate of finalists[wantedTier]) {
        const exact = exactRecruitmentCandidate(
          candidate,
          comparisonOpponentRatings,
          maxPlayers,
          targetBoardCount,
          isLeagueMatch,
          current,
          currentExpectedShare
        );
        if (exact.tier >= wantedTier) {
          best = exact;
          targetTier = exact.tier;
          break;
        }
      }
      if (best) break;
    }

    if (!best && bestAny) {
      best = exactRecruitmentCandidate(
        bestAny,
        comparisonOpponentRatings,
        maxPlayers,
        targetBoardCount,
        isLeagueMatch,
        current,
        currentExpectedShare
      );
      targetTier = Math.max(1, best.tier);
    }

    if (!best) {
      const strongestBucket = buckets[buckets.length - 1];
      const recruitCount = Math.max(1, missingForFullComparison);
      const ratings = Array.from({ length: recruitCount }, () => strongestBucket.rep);
      const projectedRatings = [...p2kRatings, ...ratings].sort((x, y) => y - x);
      const candidate = {
        ratings,
        buckets: [strongestBucket],
        cost: recruitCount * strongestBucket.cost,
        recruitCount,
        projectedRatings,
        cheap: compareRecruitmentLineupsCheap(projectedRatings, comparisonOpponentRatings, maxPlayers)
      };
      best = exactRecruitmentCandidate(
        candidate,
        comparisonOpponentRatings,
        maxPlayers,
        targetBoardCount,
        isLeagueMatch,
        current,
        currentExpectedShare
      );
      targetTier = Math.max(1, best.tier);
    }

    const display = portfolioDisplayBounds(best);
    const countText = `${best.recruitCount} eligible player${best.recruitCount === 1 ? "" : "s"}`;
    const ratingText = display.lower === null
      ? `up to ${display.upper}`
      : display.upper === null
        ? `${display.lower}+`
        : display.lower === display.upper ? String(display.lower) : `${display.lower}–${display.upper}`;
    const targetLabel = targetLabelForTier(isLeagueMatch, targetTier, targetBoardCount);
    const relaxationDetail = targetTier >= 4
      ? ""
      : ` The preferred competitive target could not be reached with a practical portfolio, so the planner progressively reduced the requested advantage and selected the strongest practical target at level ${targetTier}.`;

    return {
      actionable: true,
      needsRecruitment: true,
      feasible: true,
      isLeagueMatch,
      targetBoardCount,
      current,
      projected: best.projected,
      targetLabel,
      targetTier,
      recruitCount: best.recruitCount,
      minimumRating: display.lower,
      maximumRating: display.upper,
      portfolioRatings: best.ratings,
      expectedScoreShare: best.expectedShare,
      maximumModeledRating: 2000,
      summary: `Recruit ${countText} rated approximately ${ratingText}.`,
      detail: `This practical portfolio targets ${targetLabel}. Projected board balance: P2K ${best.projected.p2kAdvantageBoards}, opponent ${best.projected.opponentAdvantageBoards}, ${best.projected.tiedBoards} tied across ${best.projected.boardCount} boards.` + relaxationDetail + opponentProjectionDetail
    };
  }

  function withMatchVerification(analysis, acquired) {
    if (!analysis) return null;
    const fetchedAt = Number(acquired?.fetchedAt ?? acquired?.warning?.fetchedAt);
    return { ...analysis, verification: {
      fetchedAt: Number.isFinite(fetchedAt) && fetchedAt > 0 ? fetchedAt : null,
      cacheState: String(acquired?.cacheState || "")
    } };
  }

  async function loadAnalyzedMatch(url, signal, synchronized = false) {
    if (signal.aborted) throw new CancellationError();
    // Explicit Analyze/Retry await a foreground conditional revalidation, even
    // inside the normal five-minute cache TTL. Synchronized analyses may reuse
    // recent data; if stale, await the refresh already started by the coordinator.
    const options = { signal, attempts: REQUEST_ATTEMPTS };
    let acquired = await window.P2K_API_CLIENT.jsonDetailed(url, {
      ...options, cacheMode: synchronized ? "default" : "network-only"
    });
    if (synchronized && acquired.cacheState === "STALE") {
      acquired = await window.P2K_API_CLIENT.jsonDetailed(url, { ...options, cacheMode: "network-only" });
    }
    if (signal.aborted) throw new CancellationError();
    return withMatchVerification(analyzeMatch(acquired.data), acquired);
  }

  function verificationNote(match) {
    const verification = match.verification;
    if (!verification) return "";
    const checked = verification.fetchedAt ? formatStartDate(verification.fetchedAt / 1000) : "unavailable";
    const fallback = verification.cacheState === "STALE_IF_ERROR" || verification.cacheState === "STALE";
    const message = verification.cacheState === "STALE_IF_ERROR" ? " · Refresh failed; cached data retained. Predictions may have changed."
      : verification.cacheState === "STALE" ? " · Older cached data; predictions may have changed." : "";
    return `<div class="p2k-match-verification${fallback ? " p2k-warning" : ""}">Last verified: ${escapeHTML(checked + message)}</div>`;
  }

  function retainedMatchNote() {
    const count = state.matches.filter(match => ["STALE", "STALE_IF_ERROR"].includes(match.verification?.cacheState)).length;
    const matchNote = count ? ` ${count} match${count === 1 ? " uses" : "es use"} older cached data; predictions may have changed.` : "";
    return matchNote + (state.registrationIndexFallback ? " Registration list refresh failed; cached list used." : "");
  }

  function analyzeMatch(match) {
    const p2kTeam = findP2KTeam(match);
    const opponentTeam = findOpponentTeam(match, p2kTeam);

    if (!p2kTeam || !opponentTeam) return null;

    const p2kPlayers = players(p2kTeam);
    const opponentPlayers = players(opponentTeam);
    const bounds = ratingBounds(match);
    const maxPlayers = maximumTeamPlayers(match);
    const minPlayers = minimumTeamPlayers(match);
    const eligibleP2KPlayers = ratedPlayers(p2kTeam, bounds).length;
    const p2kLineup = selectedLineupRatings(p2kTeam, maxPlayers, bounds);
    const opponentLineup = selectedLineupRatings(opponentTeam, maxPlayers, bounds);
    const lineupComparison = compareLineups(p2kLineup, opponentLineup);
    const detailedAnalysis = detailedLineupAnalysis(
      p2kTeam,
      opponentTeam,
      bounds,
      maxPlayers
    );
    const hasEnoughEligiblePlayers = minPlayers <= 0 || eligibleP2KPlayers >= minPlayers;
    if (!hasEnoughEligiblePlayers) {
      detailedAnalysis.p2kWinProbability = 0;
      detailedAnalysis.opponentWinProbability = 1;
      detailedAnalysis.drawProbability = 0;
      detailedAnalysis.minimumEligibilityForfeit = true;
    }
    const hasDefinedMaximumPlayers = Number.isFinite(maxPlayers);
    const hasReachedEligibleMaximumPlayers =
      hasDefinedMaximumPlayers && eligibleP2KPlayers >= maxPlayers;
    const hasLineupAdvantage = Boolean(
      lineupComparison && lineupComparison.opponentAdvantage < 0
    );
    const leagueMatches = matchingLeagueAcronyms(match?.name);
    const recruitmentRecommendation = buildRecruitmentRecommendation(
      match,
      p2kTeam,
      opponentTeam,
      bounds,
      maxPlayers,
      minPlayers,
      leagueMatches.length > 0
    );
    const priorityReasons = [];

    /*
     * A league acronym normally makes the match a priority. However, when
     * P2K already has a significant projected lineup advantage, the league
     * criterion alone does not turn the match into a priority. Other risk
     * criteria below can still make it a priority.
     */
    const hasSignificantP2KLineupAdvantage =
      lineupComparison &&
      lineupComparison.opponentAdvantage <= -SIGNIFICANT_P2K_LINEUP_ADVANTAGE;

    if (leagueMatches.length > 0 && !hasSignificantP2KLineupAdvantage) {
      priorityReasons.push(`League match: ${leagueMatches.join(", ")}.`);
    }

    if (opponentPlayers.length > p2kPlayers.length) {
      priorityReasons.push(
        `${opponentTeam.name || "The opponent"} has ${opponentPlayers.length} registered players; ` +
        `Promote to King has ${p2kPlayers.length}.`
      );
    }

    if (lineupComparison && lineupComparison.opponentAdvantage > 0) {
      priorityReasons.push(
        `The opponent's projected lineup averages ${Math.round(lineupComparison.opponentAdvantage)} rating points higher ` +
        `across ${lineupComparison.boardCount} compared board${lineupComparison.boardCount === 1 ? "" : "s"}.`
      );
    }

    if (minPlayers > 0 && eligibleP2KPlayers < minPlayers) {
      priorityReasons.push(
        `Promote to King has ${eligibleP2KPlayers} eligible registered player${eligibleP2KPlayers === 1 ? "" : "s"}; ` +
        `the match requires at least ${minPlayers}.`
      );
    }

    const startTimestamp = Number(match?.start_time);

    return {
      raw: match,
      name: String(match?.name || "Unnamed match"),
      url: String(match?.url || match?.["@id"] || "#"),
      cacheKey: String(match?.["@id"] || match?.url || match?.name || Math.random()),
      detailId: `p2kMatchDetails_${stableHash(match?.["@id"] || match?.url || match?.name)}`,
      startTimestamp: Number.isFinite(startTimestamp) ? startTimestamp : Number.POSITIVE_INFINITY,
      p2kTeam,
      opponentTeam,
      p2kPlayerCount: p2kPlayers.length,
      opponentPlayerCount: opponentPlayers.length,
      eligibleP2KPlayers,
      minPlayers,
      maxPlayers,
      lineupComparison,
      detailedAnalysis,
      recruitmentRecommendation,
      hasEnoughEligiblePlayers,
      hasDefinedMaximumPlayers,
      hasReachedEligibleMaximumPlayers,
      hasLineupAdvantage,
      isLeagueMatch: leagueMatches.length > 0,
      locked: p2kTeam.locked === true,
      explicitlyOpen: p2kTeam.locked === false,
      /*
       * League matches are never lockable. A non-league match is lockable
       * only when max_team_players is explicitly defined and P2K has enough
       * rating-eligible registrations to fill that limit. Unlimited matches
       * are never lockable.
       */
      isLockable:
        p2kTeam.locked === false &&
        leagueMatches.length === 0 &&
        hasReachedEligibleMaximumPlayers &&
        hasLineupAdvantage,
      isPriority: priorityReasons.length > 0,
      priorityReasons
    };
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

  function formatRecruitmentStartDate(timestamp) {
    if (!Number.isFinite(timestamp)) return "start unavailable";
    const date=new Date(timestamp*1000);
    const formatted=new Intl.DateTimeFormat("en-GB",{
      day:"2-digit",month:"2-digit",year:"numeric",hour:"2-digit",minute:"2-digit",hour12:false,timeZoneName:"short"
    }).format(date);
    const zone=Intl.DateTimeFormat().resolvedOptions().timeZone||"UTC";
    return formatted+" ("+zone+")";
  }

  function roundedRecruitmentRatingBounds(recommendation) {
    if (!recommendation) return { lower: null, upper: null };
    const lower = Number.isFinite(recommendation.minimumRating)
      ? recommendation.minimumRating
      : null;
    const upper = Number.isFinite(recommendation.maximumRating)
      ? recommendation.maximumRating
      : null;
    return { lower, upper };
  }

  function recruitmentRatingPhrase(recommendation) {
    const { lower, upper } = roundedRecruitmentRatingBounds(recommendation);

    if (Number.isFinite(lower) && Number.isFinite(upper)) {
      if (lower < upper) return `rated ${lower}–${upper}`;
      return `rated ${upper}`;
    }
    if (Number.isFinite(upper)) return `rated up to ${upper}`;
    if (Number.isFinite(lower)) return `rated ${lower} or above`;
    return "with any eligible rating";
  }

  function conciseRecruitmentText(match, includeStart = true) {
    const recommendation = match?.recruitmentRecommendation;
    if (!recommendation?.needsRecruitment || !Number.isFinite(recommendation.recruitCount)) {
      return recommendation?.summary || "No recruitment needed";
    }
    const count = recommendation.recruitCount;
    const need = `${count} player${count === 1 ? "" : "s"} ${recruitmentRatingPhrase(recommendation)} needed`;
    return includeStart
      ? `${need}. Starts ${formatRecruitmentStartDate(match.startTimestamp)}`
      : `${need}.`;
  }


  function formatMaximumPlayers(value) {
    return Number.isFinite(value) ? String(value) : "No limit";
  }


  function medianNumber(values) {
    const sorted = (Array.isArray(values) ? values : [])
      .map(Number)
      .filter(Number.isFinite)
      .sort((a, b) => a - b);
    if (!sorted.length) return null;
    const middle = Math.floor(sorted.length / 2);
    return sorted.length % 2
      ? sorted[middle]
      : (sorted[middle - 1] + sorted[middle]) / 2;
  }

  function playerTimeoutRate(player) {
    for (const field of ["timeout_percent", "timeout_percentage", "timeout_rate", "timeout"]) {
      const value = Number(player?.[field]);
      if (!Number.isFinite(value) || value < 0) continue;
      return value;
    }
    return null;
  }

  function matchRuleCategory(match) {
    const rules = String(match?.raw?.settings?.rules || "").toLowerCase();
    return rules.includes("960") ? "chess960" : "classical";
  }

  function aggregateRegisteredPlayers() {
    const rows = new Map();

    state.matches.forEach(match => {
      const category = matchRuleCategory(match);
      players(match.p2kTeam).forEach(player => {
        const username = String(player?.username || "").trim();
        if (!username) return;
        const key = username.toLowerCase();
        let row = rows.get(key);
        if (!row) {
          row = {
            username,
            key,
            registrations: 0,
            classicalRatings: [],
            chess960Ratings: [],
            classicalTimeoutRates: [],
            chess960TimeoutRates: [],
            matches: []
          };
          rows.set(key, row);
        }
        row.registrations += 1;
        const rating = Number(player?.rating);
        const timeout = playerTimeoutRate(player);
        const ratingList = category === "chess960" ? row.chess960Ratings : row.classicalRatings;
        const timeoutList = category === "chess960" ? row.chess960TimeoutRates : row.classicalTimeoutRates;
        if (Number.isFinite(rating) && rating > 0) ratingList.push(rating);
        if (timeout !== null) timeoutList.push(timeout);
        row.matches.push({
          name: match.name,
          url: match.url,
          opponent: String(match.opponentTeam?.name || "Opponent"),
          category,
          rating: Number.isFinite(rating) && rating > 0 ? rating : null,
          timeout,
          startTimestamp: match.startTimestamp
        });
      });
    });

    return [...rows.values()].map(row => ({
      ...row,
      classicalRating: medianNumber(row.classicalRatings),
      chess960Rating: medianNumber(row.chess960Ratings),
      classicalTimeoutRate: medianNumber(row.classicalTimeoutRates),
      chess960TimeoutRate: medianNumber(row.chess960TimeoutRates)
    }));
  }

  function compareNullableNumbers(left, right, direction = "desc") {
    const leftFinite = Number.isFinite(left);
    const rightFinite = Number.isFinite(right);
    if (leftFinite && !rightFinite) return -1;
    if (!leftFinite && rightFinite) return 1;
    if (!leftFinite && !rightFinite) return 0;
    return direction === "asc" ? left - right : right - left;
  }

  function playerSortValue(row, field) {
    if (field === "classical") return row.classicalRating;
    if (field === "chess960") return row.chess960Rating;
    if (field === "classicalTimeout") return row.classicalTimeoutRate;
    if (field === "chess960Timeout") return row.chess960TimeoutRate;
    if (field === "registrations") return row.registrations;
    return row.username;
  }

  function setPlayerSort(mode, render = true) {
    state.playerSortMode = String(mode || "registrations-desc");
    if (playerSortSelect) playerSortSelect.value = state.playerSortMode;
    if (render) renderPlayers();
  }

  function togglePlayerSort(field) {
    const current = state.playerSortMode || "registrations-desc";
    const [currentField, currentDirection] = current.split("-");
    const defaultDirection = field === "name" || field.includes("Timeout") ? "asc" : "desc";
    const direction = currentField === field
      ? (currentDirection === "asc" ? "desc" : "asc")
      : defaultDirection;
    setPlayerSort(`${field}-${direction}`);
  }

  function sortedRegisteredPlayers(rows) {
    const mode = state.playerSortMode || playerSortSelect?.value || "registrations-desc";
    const splitAt = mode.lastIndexOf("-");
    const field = splitAt > 0 ? mode.slice(0, splitAt) : "registrations";
    const direction = splitAt > 0 ? mode.slice(splitAt + 1) : "desc";
    return [...rows].sort((left, right) => {
      let result = 0;
      if (field === "name") {
        result = left.username.localeCompare(right.username, undefined, { sensitivity: "base" });
        if (direction === "desc") result *= -1;
      } else if (field === "registrations") {
        result = direction === "asc" ? left.registrations - right.registrations : right.registrations - left.registrations;
      } else {
        result = compareNullableNumbers(playerSortValue(left, field), playerSortValue(right, field), direction);
      }
      return result || left.username.localeCompare(right.username, undefined, { sensitivity: "base" });
    });
  }

  function playerSortHeader(field, label) {
    const [activeField, direction] = (state.playerSortMode || "").split(/-(?=[^-]+$)/);
    const active = activeField === field;
    return `<button class="p2k-player-sort-button${active ? " is-active" : ""}" data-player-sort-field="${escapeHTML(field)}" type="button">${escapeHTML(label)}<span aria-hidden="true">${active ? (direction === "asc" ? "▲" : "▼") : "↕"}</span></button>`;
  }

  function openPlayerMatches(player, trigger) {
    const rows = [...player.matches].sort((a, b) => Number(a.startTimestamp || 0) - Number(b.startTimestamp || 0));
    openSharedChartModal({
      titleHTML: `${escapeHTML(player.username)} — registered matches (${rows.length})`,
      trigger,
      bodyHTML: `<p class="p2k-player-profile-action"><a href="https://www.chess.com/member/${encodeURIComponent(player.username)}" target="_blank" rel="noopener noreferrer">Open ${escapeHTML(player.username)}’s Chess.com profile</a></p><div class="p2k-player-match-list">${rows.map(match => `
        <a class="p2k-player-match-row" href="${escapeHTML(match.url)}" target="_blank" rel="noopener noreferrer">
          <span class="p2k-player-match-main"><strong>${escapeHTML(match.name)}</strong><small>vs ${escapeHTML(match.opponent)} · ${match.category === "chess960" ? "Chess960" : "Classical"}</small></span>
          <span class="p2k-player-match-values"><span>Rating ${Number.isFinite(match.rating) ? Math.round(match.rating) : "—"}</span><span>Timeout ${Number.isFinite(match.timeout) ? `${Math.round(match.timeout * 10) / 10}%` : "—"}</span></span>
        </a>`).join("")}</div>`
    });
  }

  function renderPlayers() {
    if (!playerResults || !playerSummary) return;
    if (!state.processed) {
      playerSummary.innerHTML = "";
      playerResults.innerHTML = '<div class="p2k-empty">Analyze upcoming matches to build the registered-player list.</div>';
      return;
    }

    const allPlayers = aggregateRegisteredPlayers();
    const totalRegistrations = allPlayers.reduce((sum, player) => sum + player.registrations, 0);
    const classicalCount = allPlayers.filter(player => Number.isFinite(player.classicalRating)).length;
    const chess960Count = allPlayers.filter(player => Number.isFinite(player.chess960Rating)).length;
    playerSummary.innerHTML = `
      <div class="p2k-player-stat"><span>Unique players</span><strong>${allPlayers.length}</strong></div>
      <div class="p2k-player-stat"><span>Total registrations</span><strong>${totalRegistrations}</strong></div>
      <div class="p2k-player-stat"><span>Classical ratings</span><strong>${classicalCount}</strong></div>
      <div class="p2k-player-stat"><span>Chess960 ratings</span><strong>${chess960Count}</strong></div>
    `;

    const query = normalizedSearchText(playerSearchInput?.value);
    const filtered = sortedRegisteredPlayers(allPlayers.filter(player => !query || normalizedSearchText(player.username).includes(query)));

    if (!filtered.length) {
      playerResults.innerHTML = `<div class="p2k-empty">${allPlayers.length ? "No registered player matches this search." : "No Promote to King registration was found in the analyzed matches."}</div>`;
      return;
    }

    const ratingCell = value => Number.isFinite(value) ? String(Math.round(value)) : '<span class="p2k-player-missing">—</span>';
    const timeoutCell = value => Number.isFinite(value) ? `${Math.round(value * 10) / 10}%` : '<span class="p2k-player-missing">—</span>';

    playerResults.innerHTML = `
      <p class="p2k-player-table-caption">Showing ${filtered.length} of ${allPlayers.length} registered player${allPlayers.length === 1 ? "" : "s"}. Values are medians of the relevant classical or Chess960 match-sheet observations.</p>
      <div class="p2k-player-table-wrap">
        <table class="p2k-player-table" aria-label="Registered Promote to King players">
          <thead><tr>
            <th scope="col">${playerSortHeader("name", "Player")}</th>
            <th scope="col">${playerSortHeader("classical", "Classical")}</th>
            <th scope="col">${playerSortHeader("chess960", "Chess960")}</th>
            <th scope="col">${playerSortHeader("classicalTimeout", "Classical timeout")}</th>
            <th scope="col">${playerSortHeader("chess960Timeout", "Chess960 timeout")}</th>
            <th scope="col">${playerSortHeader("registrations", "Registrations")}</th>
          </tr></thead>
          <tbody>${filtered.map(player => `<tr class="p2k-player-row" data-player-key="${escapeHTML(player.key)}" tabindex="0" role="button" aria-label="Show matches for ${escapeHTML(player.username)}">
            <td><span class="p2k-player-name">${escapeHTML(player.username)}</span></td>
            <td>${ratingCell(player.classicalRating)}</td>
            <td>${ratingCell(player.chess960Rating)}</td>
            <td>${timeoutCell(player.classicalTimeoutRate)}</td>
            <td>${timeoutCell(player.chess960TimeoutRate)}</td>
            <td>${player.registrations}</td>
          </tr>`).join("")}</tbody>
        </table>
      </div>`;

    playerResults.querySelectorAll("[data-player-sort-field]").forEach(button => button.addEventListener("click", () => togglePlayerSort(button.dataset.playerSortField)));
    const rowsByKey = new Map(allPlayers.map(player => [player.key, player]));
    playerResults.querySelectorAll(".p2k-player-row").forEach(row => {
      const activate = () => { const player = rowsByKey.get(row.dataset.playerKey); if (player) openPlayerMatches(player, row); };
      row.addEventListener("click", event => { if (!event.target.closest("button")) activate(); });
      row.addEventListener("keydown", event => { if (event.key === "Enter" || event.key === " ") { event.preventDefault(); activate(); } });
    });
  }

  function setUpcomingSection(section, focus = true) {
    if (!upcomingMatchesTab || !upcomingPlayersTab || !upcomingMatchesPanel || !upcomingPlayersPanel) return;
    const playersSelected = section === "players";
    state.upcomingSection = playersSelected ? "players" : "matches";
    upcomingMatchesTab.setAttribute("aria-selected", playersSelected ? "false" : "true");
    upcomingPlayersTab.setAttribute("aria-selected", playersSelected ? "true" : "false");
    upcomingMatchesTab.tabIndex = playersSelected ? -1 : 0;
    upcomingPlayersTab.tabIndex = playersSelected ? 0 : -1;
    upcomingMatchesPanel.hidden = playersSelected;
    upcomingPlayersPanel.hidden = !playersSelected;
    if (playersSelected) renderPlayers();
    if (focus) (playersSelected ? upcomingPlayersTab : upcomingMatchesTab).focus({ preventScroll: true });
  }

  function filteredAndSortedMatches() {
    const lockFilter = selectedValue("p2kLockFilter", "open");
    const sortMode = selectedValue("p2kSortMode", "date");
    const lockableFilter = selectedValue("p2kLockableFilter", "all");
    const searchQuery = normalizedSearchText(matchSearchInput.value);

    const filtered = state.matches.filter(match => {
      if (lockFilter !== "all" && !match.explicitlyOpen) return false;
      if (lockableFilter === "lockable" && !match.isLockable) return false;

      if (searchQuery) {
        const searchableText = normalizedSearchText([
          match.name,
          match.opponentTeam?.name,
          match.p2kTeam?.name,
          match.url
        ].join(" "));
        if (!searchableText.includes(searchQuery)) return false;
      }

      return true;
    });

    filtered.sort((a, b) => {
      if (sortMode === "priority" && a.isPriority !== b.isPriority) {
        return Number(b.isPriority) - Number(a.isPriority);
      }

      return a.startTimestamp - b.startTimestamp || a.name.localeCompare(b.name);
    });

    return filtered;
  }

  function comparisonValueClass(value, otherValue, p2kColumn) {
    if (value === otherValue) return "p2k-neutral-value";
    const p2kFavored = p2kColumn ? value > otherValue : value < otherValue;
    return p2kFavored ? "p2k-favorable" : "p2k-unfavorable";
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
      `<span><i class="p2k-chart-swatch" style="background:#91e09a"></i>${escapeHTML(p2kName)} eligible</span>`,
      hasTeam1NonEligible
        ? `<span><i class="p2k-chart-swatch" style="background:rgba(145,224,154,.34)"></i>${escapeHTML(p2kName)} non-eligible</span>`
        : "",
      `<span><i class="p2k-chart-swatch" style="background:#ff8b79"></i>${escapeHTML(opponentName)} eligible</span>`,
      hasTeam2NonEligible
        ? `<span><i class="p2k-chart-swatch" style="background:rgba(255,139,121,.34)"></i>${escapeHTML(opponentName)} non-eligible</span>`
        : ""
    ].filter(Boolean).join("");

    return `
      ${large ? "" : `<div class="p2k-chart-heading"><div class="p2k-chart-title">Registered players by rating bracket (100 Elo)${infoMarkHTML("Bars show registered players in each 100-Elo bracket. Solid bars are rating-eligible; translucent bars are outside the match rating window. Hover or tap a bar for the exact count.", "Rating bracket chart information")}</div>${expandButton}</div>`}
      <div class="p2k-chart-wrap">
        <div class="p2k-chart-scroll">
          <svg class="p2k-chart-svg" width="${chartWidth}" height="${chartBottom + bottomPadding}" viewBox="0 0 ${chartWidth} ${chartBottom + bottomPadding}" role="img" aria-label="Registered eligible and non-eligible players by rating bracket for ${escapeAttribute(p2kName)} and ${escapeAttribute(opponentName)}">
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
      ${large ? "" : `<div class="p2k-chart-heading"><div class="p2k-chart-title">Cumulative registered players at or above rating (100 Elo steps)${infoMarkHTML("Each point is the number of registered players rated at or above that 100-Elo threshold. Hover or tap a point for the exact total.", "Cumulative chart information")}</div>${expandButton}</div>`}
      <div class="p2k-chart-wrap">
        <div class="p2k-chart-scroll">
          <svg class="p2k-chart-svg" width="${chartWidth}" height="${chartBottom + bottomPadding}" viewBox="0 0 ${chartWidth} ${chartBottom + bottomPadding}" role="img" aria-label="Cumulative registered player counts at or above each rating threshold for ${escapeAttribute(p2kName)} and ${escapeAttribute(opponentName)}">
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



  function visibleModalRegion() {
    const ownHeight = Math.max(document.documentElement.scrollHeight, document.body?.scrollHeight || 0, window.innerHeight || 0);
    let top = window.visualViewport?.offsetTop || 0;
    let bottom = top + (window.visualViewport?.height || window.innerHeight || ownHeight);
    try {
      if (window.parent !== window && window.frameElement) {
        const frameRect = window.frameElement.getBoundingClientRect();
        const parentViewport = window.parent.visualViewport;
        const parentTop = parentViewport?.offsetTop || 0;
        const parentBottom = parentTop + (parentViewport?.height || window.parent.innerHeight || frameRect.height);
        top = Math.max(0, parentTop - frameRect.top);
        bottom = Math.min(ownHeight, parentBottom - frameRect.top);
      }
    } catch (_) { /* Cross-origin embeds use the local viewport. */ }
    if (!Number.isFinite(top)) top = 0;
    if (!Number.isFinite(bottom) || bottom <= top) bottom = Math.min(ownHeight, top + (window.innerHeight || 600));
    return { top: Math.max(0, top), bottom: Math.max(top + 1, bottom), height: Math.max(1, bottom - top), ownHeight };
  }

  function positionModalInVisibleViewport(modal) {
    if (!modal || modal.hidden) return;
    const region = visibleModalRegion();
    const margin = Math.min(18, Math.max(8, Math.floor(region.height * .04)));
    modal.style.alignItems = "flex-start";
    modal.style.paddingTop = `${region.top + margin}px`;
    modal.style.paddingBottom = `${Math.max(margin, region.ownHeight - region.bottom + margin)}px`;
    const dialog = modal.querySelector(".p2k-chart-modal-dialog");
    if (dialog) dialog.style.maxHeight = `${Math.max(180, region.height - margin * 2)}px`;
  }

  function positionOpenModals() {
    [chartModal, copyChoiceModal, copyModal].forEach(positionModalInVisibleViewport);
  }

  function installModalViewportListeners() {
    const schedule = () => window.requestAnimationFrame(positionOpenModals);
    window.addEventListener("resize", schedule, { passive: true });
    window.addEventListener("scroll", schedule, { passive: true });
    window.visualViewport?.addEventListener("resize", schedule, { passive: true });
    window.visualViewport?.addEventListener("scroll", schedule, { passive: true });
    try {
      if (window.parent !== window) {
        window.parent.addEventListener("resize", schedule, { passive: true });
        window.parent.addEventListener("scroll", schedule, { passive: true });
        window.parent.visualViewport?.addEventListener("resize", schedule, { passive: true });
        window.parent.visualViewport?.addEventListener("scroll", schedule, { passive: true });
      }
    } catch (_) { /* Cross-origin parent. */ }
  }


  function openSharedChartModal({ titleHTML = "", bodyHTML = "", trigger = null, afterRender = null } = {}) {
    if (!chartModal || !chartModalTitle || !chartModalBody || !chartModalClose) return false;
    lastChartModalTrigger = trigger;
    chartModalTitle.innerHTML = String(titleHTML || "");
    chartModalBody.innerHTML = String(bodyHTML || "");
    chartModal.hidden = false;
    chartModal.setAttribute("aria-hidden", "false");
    positionModalInVisibleViewport(chartModal);
    if (typeof afterRender === "function") afterRender(chartModalBody);
    chartModalClose.focus();
    return true;
  }

  function openChartModal(matchKey, chartType = "distribution", triggerButton = null) {
    const match = state.matches.find(item => item.cacheKey === matchKey);
    if (!match?.detailedAnalysis) return;

    const p2kName = "Promote to King";
    const opponentName = String(match.opponentTeam.name || "Other team");
    const cumulative = chartType === "cumulative";
    openSharedChartModal({
      titleHTML: cumulative
        ? `${escapeHTML(match.name)} — cumulative players at or above rating${infoMarkHTML("Each point is the number of registered players rated at or above that 100-Elo threshold. Hover or tap a point for the exact total.", "Cumulative chart information")}`
        : `${escapeHTML(match.name)} — registered players by rating bracket${infoMarkHTML("Bars show registered players in each 100-Elo bracket. Solid bars are rating-eligible; translucent bars are outside the match rating window. Hover or tap a bar for the exact count.", "Rating bracket chart information")}`,
      bodyHTML: cumulative
        ? renderCumulativeRatingHTML(match.detailedAnalysis.cumulativeRatingData, p2kName, opponentName, { large: true })
        : renderRatingHistogramHTML(match.detailedAnalysis.ratingBracketHistogram, match.detailedAnalysis.ratingStatistics, p2kName, opponentName, { large: true }),
      trigger: triggerButton
    });
  }

  function closeChartModal() {
    if (chartModal.hidden) return;
    chartModal.hidden = true;
    chartModal.setAttribute("aria-hidden", "true");
    chartModalBody.innerHTML = "";
    lastChartModalTrigger?.focus();
    lastChartModalTrigger = null;
  }


  window.P2K_UPCOMING_CHART_MODAL = Object.freeze({
    open: openSharedChartModal,
    close: closeChartModal
  });

  function recruitmentPanelHTML(match) {
    const recommendation = match.recruitmentRecommendation;
    if (!recommendation) return "";

    const panelClass = recommendation.needsRecruitment
      ? "p2k-recruitment-panel p2k-recruitment-needed"
      : "p2k-recruitment-panel p2k-recruitment-ready";
    const goalInformation = match.isLeagueMatch
      ? "League matches must first reach the minimum-player requirement, then target a significant P2K board advantage: at least a 20% net board margin (normally a minimum of two extra advantageous boards, or one when only one board is available), and at least 60% of paired boards rated in P2K's favour."
      : "Friendly matches recruit until P2K meets the match minimum, has at least as many eligible players as the opponent's usable lineup, and is at least as likely to win as the opponent. The model recommends the lowest tested player count reaching all three conditions.";

    return `
      <div class="${panelClass}">
        <div class="p2k-recruitment-title">
          Recruitment recommendation
          ${infoMarkHTML(goalInformation, "Recruitment target")}
        </div>
        <div class="p2k-recruitment-main">${escapeHTML(recommendation.needsRecruitment ? conciseRecruitmentText(match, false) : recommendation.summary)}</div>
        ${recommendation.needsRecruitment ? "" : `<div class="p2k-recruitment-meta">${escapeHTML(recommendation.detail)}</div>`}
      </div>
    `;
  }

  function recruitmentRecapItemHTML(match) {
    return `
      <li>
        <a href="${escapeAttribute(match.url)}" target="_blank" rel="noopener noreferrer">${escapeHTML(match.name)}</a>
        — ${escapeHTML(conciseRecruitmentText(match, true))}
      </li>
    `;
  }

  function renderRecruitmentRecap() {
    if (MODE.embeddedSingleMatch || !state.processed) {
      recruitmentRecap.hidden = true;
      recruitmentRecap.innerHTML = "";
      return;
    }

    const nowTimestamp = Date.now() / 1000;
    const recapEndTimestamp = nowTimestamp + (10 * 24 * 60 * 60);
    const openRecruitmentMatches = state.matches
      .filter(match =>
        match.recruitmentRecommendation?.needsRecruitment &&
        match.p2kTeam?.locked === false &&
        Number.isFinite(match.startTimestamp) &&
        match.startTimestamp >= nowTimestamp &&
        match.startTimestamp <= recapEndTimestamp
      )
      .sort((a, b) => a.startTimestamp - b.startTimestamp || a.name.localeCompare(b.name));
    const leagueMatches = openRecruitmentMatches.filter(match => match.isLeagueMatch);
    const friendlyMatches = openRecruitmentMatches.filter(match => !match.isLeagueMatch);
    const groupHTML = (title, matches, emptyText) => `
      <div class="p2k-recruitment-group">
        <div class="p2k-recruitment-group-heading">${escapeHTML(title)}</div>
        ${matches.length > 0
          ? `<ul class="p2k-recruitment-list">${matches.map(recruitmentRecapItemHTML).join("")}</ul>`
          : `<div class="p2k-recruitment-empty">${escapeHTML(emptyText)}</div>`}
      </div>
    `;
    const expanded = state.recruitmentRecapExpanded === true;

    recruitmentRecap.innerHTML = `
      <div class="p2k-recruitment-recap-header">
        <div class="p2k-recruitment-recap-title">
          <button class="p2k-recruitment-recap-toggle" type="button" aria-expanded="${expanded}" aria-controls="p2kRecruitmentRecapBody">
            <span class="p2k-recruitment-recap-chevron" aria-hidden="true">▶</span>
            <span>Recruitment recap — next 10 days</span>
          </button>
          ${infoMarkHTML("Only matches starting during the next 10 days are included. League matches are listed first. Friendly matches remain listed whenever P2K is below the match minimum, has fewer eligible players than the opponent's usable lineup, or is less likely to win. Rating ranges are rounded down at the lower bound and up at the upper bound to the nearest hundred.", "Recruitment recap methodology")}
        </div>
        <div class="p2k-recruitment-recap-actions">
          <button class="p2k-recruitment-copy" type="button" title="Choose how to copy the recruitment recap" aria-label="Choose how to copy the recruitment recap">
            <span class="p2k-copy-icon" aria-hidden="true">
              <svg viewBox="0 0 20 20" focusable="false">
                <rect x="6.5" y="6.5" width="9" height="10" rx="1.5"></rect>
                <path d="M4.5 13.5h-1a1.5 1.5 0 0 1-1.5-1.5V3.5A1.5 1.5 0 0 1 3.5 2h8A1.5 1.5 0 0 1 13 3.5v1"></path>
              </svg>
            </span>
          </button>
        </div>
      </div>
      <div id="p2kRecruitmentRecapBody" class="p2k-recruitment-recap-body" ${expanded ? "" : "hidden"}>
        <div class="p2k-recruitment-recap-intro">
          ${openRecruitmentMatches.length} open match${openRecruitmentMatches.length === 1 ? "" : "es"} starting within the next 10 days require${openRecruitmentMatches.length === 1 ? "s" : ""} recruitment.
        </div>
        ${groupHTML("League matches", leagueMatches, "No open league match starting within the next 10 days currently requires recruitment.")}
        ${groupHTML("Friendly matches", friendlyMatches, "No open friendly match starting within the next 10 days currently requires recruitment.")}
      </div>
    `;
    recruitmentRecap.hidden = false;
    bindRecruitmentRecapControls();
  }

  function detailedInfoHTML(match) {
    const details = match.detailedAnalysis;
    const p2kName = "Promote to King";
    const opponentName = String(match.opponentTeam.name || "Other team");

    if (!details) {
      return `
        <div id="${escapeHTML(match.detailId)}" class="p2k-expanded-details">
          Detailed lineup analysis is unavailable.
        </div>
      `;
    }

    const advantage = details.boardAdvantages;
    const p2kRegisteredClass = comparisonValueClass(
      match.p2kPlayerCount,
      match.opponentPlayerCount,
      true
    );
    const opponentRegisteredClass = comparisonValueClass(
      match.opponentPlayerCount,
      match.p2kPlayerCount,
      false
    );
    const p2kRatingEligibleClass = comparisonValueClass(
      details.p2kRatingEligibleCount,
      details.opponentRatingEligibleCount,
      true
    );
    const opponentRatingEligibleClass = comparisonValueClass(
      details.opponentRatingEligibleCount,
      details.p2kRatingEligibleCount,
      false
    );
    const p2kStrengthClass = comparisonValueClass(
      details.p2kRegisteredStrength,
      details.opponentRegisteredStrength,
      true
    );
    const opponentStrengthClass = comparisonValueClass(
      details.opponentRegisteredStrength,
      details.p2kRegisteredStrength,
      false
    );
    const p2kEligibleStrengthClass = comparisonValueClass(
      details.p2kEligibleStrength,
      details.opponentEligibleStrength,
      true
    );
    const opponentEligibleStrengthClass = comparisonValueClass(
      details.opponentEligibleStrength,
      details.p2kEligibleStrength,
      false
    );

    const registrationTable = `
      <table class="p2k-detail-table" aria-label="Team registration and strength comparison">
        <thead>
          <tr>
            <th scope="col">Registration data</th>
            <th scope="col">${escapeHTML(p2kName)}</th>
            <th scope="col">${escapeHTML(opponentName)}</th>
          </tr>
        </thead>
        <tbody>
          <tr>
            <td>Registered players</td>
            <td><span class="${p2kRegisteredClass}">${formatInteger(match.p2kPlayerCount)}</span></td>
            <td><span class="${opponentRegisteredClass}">${formatInteger(match.opponentPlayerCount)}</span></td>
          </tr>
          <tr>
            <td>Rating-eligible players</td>
            <td><span class="${p2kRatingEligibleClass}">${formatInteger(details.p2kRatingEligibleCount)}</span></td>
            <td><span class="${opponentRatingEligibleClass}">${formatInteger(details.opponentRatingEligibleCount)}</span></td>
          </tr>
          <tr>
            <td>Total strength</td>
            <td><span class="${p2kStrengthClass}">${formatInteger(details.p2kRegisteredStrength)}</span></td>
            <td><span class="${opponentStrengthClass}">${formatInteger(details.opponentRegisteredStrength)}</span></td>
          </tr>
          <tr>
            <td>Eligible lineup strength (${details.boardCount} board${details.boardCount === 1 ? "" : "s"})</td>
            <td><span class="${p2kEligibleStrengthClass}">${formatInteger(details.p2kEligibleStrength)}</span></td>
            <td><span class="${opponentEligibleStrengthClass}">${formatInteger(details.opponentEligibleStrength)}</span></td>
          </tr>
        </tbody>
      </table>
    `;

    const ratingHistogram = renderRatingHistogramHTML(
      details.ratingBracketHistogram,
      details.ratingStatistics,
      p2kName,
      opponentName,
      { matchKey: match.cacheKey }
    );
    const cumulativeRatingChart = renderCumulativeRatingHTML(
      details.cumulativeRatingData,
      p2kName,
      opponentName,
      { matchKey: match.cacheKey }
    );
    const ratingStatistics = renderRatingStatisticsHTML(
      details.ratingStatistics,
      p2kName,
      opponentName
    );
    const historyChart = window.P2K_MATCH_HISTORY_UI?.placeholderHTML?.(
      match.raw?.["@id"] || match.url || match.cacheKey
    ) || "";

    if (details.boardCount === 0) {
      return `
        <div id="${escapeHTML(match.detailId)}" class="p2k-expanded-details">
          ${registrationTable}
          ${recruitmentPanelHTML(match)}
          <div class="p2k-detail-line">Detailed lineup analysis is unavailable because no eligible board can be paired.</div>
          ${cumulativeRatingChart}
          ${ratingHistogram}
          ${historyChart}
          ${ratingStatistics}
        </div>
      `;
    }

    const ratingRow = (label, pair) => {
      const p2kClass = comparisonValueClass(pair.team1, pair.team2, true);
      const opponentClass = comparisonValueClass(pair.team2, pair.team1, false);
      return `
        <tr>
          <td>${escapeHTML(label)}</td>
          <td><span class="${p2kClass}">${formatInteger(pair.team1)}</span></td>
          <td><span class="${opponentClass}">${formatInteger(pair.team2)}</span></td>
        </tr>
      `;
    };

    const p2kScoreClass = comparisonValueClass(
      details.predictedScoreTeam1,
      details.predictedScoreTeam2,
      true
    );
    const opponentScoreClass = comparisonValueClass(
      details.predictedScoreTeam2,
      details.predictedScoreTeam1,
      false
    );
    const p2kProbabilityClass = comparisonValueClass(
      details.p2kWinProbability,
      details.opponentWinProbability,
      true
    );
    const opponentProbabilityClass = comparisonValueClass(
      details.opponentWinProbability,
      details.p2kWinProbability,
      false
    );

    return `
      <div id="${escapeHTML(match.detailId)}" class="p2k-expanded-details">
        ${registrationTable}
        ${recruitmentPanelHTML(match)}

        <div class="p2k-detail-line">
          <span class="p2k-detail-label">Delta strength over eligible boards (P2K - opponent):</span>
          <span class="${signedValueClass(details.deltaStrength)}">${formatInteger(details.deltaStrength)}</span>
        </div>

        <div class="p2k-rating-title">Rating board advantage:</div>
        <table class="p2k-detail-table" aria-label="Rating board advantage">
          <thead>
            <tr>
              <th scope="col">Rating difference</th>
              <th scope="col">${escapeHTML(p2kName)}</th>
              <th scope="col">${escapeHTML(opponentName)}</th>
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

        <div class="p2k-prediction-panel ${predictionOutcomeClass(details)}">
          <table class="p2k-detail-table" aria-label="Predicted match result">
            <thead>
              <tr>
                <th scope="col">Prediction${infoMarkHTML("Win probabilities are computed from the Elo expected score of every simulated pairing over two games per board, using half-point score units so draws are included. Predicted scores use the most likely aggregate half-point result and therefore always end in .0 or .5.", "Prediction methodology")}</th>
                <th scope="col">${escapeHTML(p2kName)}</th>
                <th scope="col">${escapeHTML(opponentName)}</th>
              </tr>
            </thead>
            <tbody>
              <tr>
                <td>Predicted score</td>
                <td><span class="${p2kScoreClass}">${formatDecimal(details.predictedScoreTeam1, 1)}</span></td>
                <td><span class="${opponentScoreClass}">${formatDecimal(details.predictedScoreTeam2, 1)}</span></td>
              </tr>
              <tr>
                <td>Match win probability</td>
                <td><span class="${p2kProbabilityClass}">${formatPercentage(details.p2kWinProbability)}</span></td>
                <td><span class="${opponentProbabilityClass}">${formatPercentage(details.opponentWinProbability)}</span></td>
              </tr>
              <tr>
                <td>Match draw probability</td>
                <td colspan="2"><span class="p2k-neutral-value">${formatPercentage(details.drawProbability)}</span></td>
              </tr>
            </tbody>
          </table>

        </div>

        ${cumulativeRatingChart}
        ${ratingHistogram}
        ${historyChart}
        ${ratingStatistics}
      </div>
    `;
  }

  function cardHTML(match) {
    /* Locked green overrides priority red, as requested. */
    const cardClass = match.locked
      ? "p2k-card p2k-locked"
      : match.isPriority
        ? "p2k-card p2k-priority"
        : "p2k-card";

    const badges = [
      match.locked
        ? '<span class="p2k-badge p2k-locked-badge">Locked</span>'
        : "",
      match.isPriority
        ? '<span class="p2k-badge p2k-priority-badge">Priority</span>'
        : ""
    ].join("");

    const comparison = match.lineupComparison;
    const lineupText = comparison
      ? `Projected lineup (${comparison.boardCount} board${comparison.boardCount === 1 ? "" : "s"}): ` +
        `P2K ${Math.round(comparison.p2kAverage)} vs ${escapeHTML(match.opponentTeam.name || "Opponent")} ` +
        `${Math.round(comparison.opponentAverage)}`
      : "Projected lineup comparison unavailable";

    const reasons = match.priorityReasons.length > 0
      ? `<ul class="p2k-reasons">${match.priorityReasons.map(reason => `<li>${escapeHTML(reason)}</li>`).join("")}</ul>`
      : "";

    const detailsExpanded = state.expandedDetails.has(match.cacheKey);
    const prediction = match.detailedAnalysis;
    const predictionSummary = prediction && prediction.boardCount > 0
      ? `
        <div class="p2k-card-prediction ${predictionOutcomeClass(prediction)}">
          <div>
            <strong>Predicted score:</strong>
            Promote to King <span class="${comparisonValueClass(prediction.predictedScoreTeam1, prediction.predictedScoreTeam2, true)}">${formatDecimal(prediction.predictedScoreTeam1, 1)}</span>
            –
            <span class="${comparisonValueClass(prediction.predictedScoreTeam2, prediction.predictedScoreTeam1, false)}">${formatDecimal(prediction.predictedScoreTeam2, 1)}</span>
            ${escapeHTML(match.opponentTeam.name || "Opponent")}
          </div>
          <div>
            <strong>P2K victory probability:</strong>
            <span class="${comparisonValueClass(prediction.p2kWinProbability, prediction.opponentWinProbability, true)}">${formatPercentage(prediction.p2kWinProbability)}</span>
          </div>
        </div>`
      : "";

    return `
      <div class="${cardClass}">
        <div class="p2k-card-header">
          <div class="p2k-card-heading">
            ${badges}
            <div>
              <a class="p2k-match-title" href="${escapeHTML(match.url)}" target="_blank" rel="noopener noreferrer">
                ${escapeHTML(match.name)}
              </a>
            </div>
          </div>
          <div class="p2k-card-actions">
${MODE.includeCopy ? `            <button
              class="p2k-copy-html"
              type="button"
              data-match-key="${escapeHTML(match.cacheKey)}"
              title="Choose how to copy this match vignette"
              aria-label="Copy vignette HTML"
            >
              <span class="p2k-copy-icon" aria-hidden="true">
                <svg viewBox="0 0 20 20" focusable="false">
                  <rect x="6.5" y="6.5" width="9" height="10" rx="1.5"></rect>
                  <path d="M4.5 13.5h-1a1.5 1.5 0 0 1-1.5-1.5V3.5A1.5 1.5 0 0 1 3.5 2h8A1.5 1.5 0 0 1 13 3.5v1"></path>
                </svg>
              </span>
            </button>
` : ""}
            <button
              class="p2k-detail-toggle"
              type="button"
              data-match-key="${escapeHTML(match.cacheKey)}"
              aria-expanded="${detailsExpanded ? "true" : "false"}"
              aria-controls="${escapeHTML(match.detailId)}"
            >
              ${detailsExpanded ? "Hide details" : "Show details"}
            </button>
          </div>
        </div>
        <div class="p2k-details">
          <div><span class="p2k-date">Start:</span> ${escapeHTML(formatStartDate(match.startTimestamp))}</div>
          <div>
            Registered players: Promote to King ${match.p2kPlayerCount} / ${escapeHTML(match.opponentTeam.name || "Opponent")} ${match.opponentPlayerCount}
          </div>
          <div>
            Eligible P2K players: ${match.eligibleP2KPlayers} &nbsp;|&nbsp;
            Minimum: ${match.minPlayers} &nbsp;|&nbsp;
            Maximum per team: ${escapeHTML(formatMaximumPlayers(match.maxPlayers))}
          </div>
          <div>${lineupText}</div>
          ${verificationNote(match)}
        </div>
        ${predictionSummary}
        ${reasons}
        ${detailsExpanded ? detailedInfoHTML(match) : ""}
      </div>
    `;
  }

  function legacyCopyText(text) {
    const activeElement = document.activeElement;
    const textarea = document.createElement("textarea");
    textarea.value = text;
    textarea.setAttribute("aria-hidden", "true");
    textarea.style.position = "fixed";
    textarea.style.left = "0";
    textarea.style.top = "0";
    textarea.style.width = "1px";
    textarea.style.height = "1px";
    textarea.style.padding = "0";
    textarea.style.border = "0";
    textarea.style.opacity = "0.01";
    textarea.style.pointerEvents = "none";
    document.body.appendChild(textarea);

    let copied = false;
    try {
      textarea.focus({ preventScroll: true });
      textarea.select();
      textarea.setSelectionRange(0, textarea.value.length);
      copied = document.execCommand("copy") === true;
    } catch (_) {
      copied = false;
    } finally {
      textarea.remove();
      if (activeElement && typeof activeElement.focus === "function") {
        try { activeElement.focus({ preventScroll: true }); } catch (_) { activeElement.focus(); }
      }
    }

    return copied;
  }

  function plainTextFromHTML(html) {
    const container = document.createElement("div");
    container.innerHTML = String(html || "");
    container.querySelectorAll("style, script").forEach(element => element.remove());
    return String(container.innerText || container.textContent || "")
      .replace(/\n{3,}/g, "\n\n")
      .trim();
  }

  function legacyCopyFormattedHTML(html) {
    const activeElement = document.activeElement;
    const container = document.createElement("div");
    container.setAttribute("contenteditable", "true");
    container.setAttribute("aria-hidden", "true");
    container.style.position = "fixed";
    container.style.left = "-10000px";
    container.style.top = "0";
    container.style.width = "760px";
    container.style.opacity = "0.01";
    container.style.pointerEvents = "none";
    container.innerHTML = html;
    document.body.appendChild(container);

    const selection = window.getSelection();
    const range = document.createRange();
    let copied = false;

    try {
      range.selectNodeContents(container);
      selection.removeAllRanges();
      selection.addRange(range);
      copied = document.execCommand("copy") === true;
    } catch (_) {
      copied = false;
    } finally {
      selection.removeAllRanges();
      container.remove();
      if (activeElement && typeof activeElement.focus === "function") {
        try { activeElement.focus({ preventScroll: true }); } catch (_) { activeElement.focus(); }
      }
    }

    return copied;
  }

  async function copyHTMLSourceToClipboard(html) {
    if (legacyCopyText(html)) return "legacy-text";

    if (navigator.clipboard && window.isSecureContext && typeof navigator.clipboard.writeText === "function") {
      await navigator.clipboard.writeText(html);
      return "write-text";
    }

    throw new Error("Automatic HTML-source copy is unavailable.");
  }

  function solidFormattedClipboardHTML(html) {
    const template = document.createElement("template");
    template.innerHTML = String(html || "").trim();

    const solidTargets = template.content.querySelectorAll(
      ".p2k-card, .p2k-recruitment-recap, [id^='p2kCopiedVignette_']"
    );

    solidTargets.forEach(target => {
      target.style.setProperty("background", "#2b2b2b", "important");
      target.style.setProperty("background-color", "#2b2b2b", "important");
      target.style.setProperty("background-image", "none", "important");
      target.style.setProperty("color", "#eee", "important");
      target.setAttribute("bgcolor", "#2b2b2b");
    });

    /*
     * Rich-text editors may discard a card's background while preserving table
     * cell backgrounds. Wrap the copied object in a presentation table with
     * both CSS and the legacy bgcolor attribute for maximum compatibility.
     */
    const styleNodes = Array.from(template.content.querySelectorAll(":scope > style"));
    const styleHTML = styleNodes.map(node => node.outerHTML).join("");
    styleNodes.forEach(node => node.remove());

    const bodyHTML = Array.from(template.content.childNodes)
      .map(node => node.outerHTML ?? node.textContent ?? "")
      .join("");

    return `${styleHTML}<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" bgcolor="#2b2b2b" style="width:100%;max-width:760px;border-collapse:collapse;background:#2b2b2b !important;background-color:#2b2b2b !important;background-image:none !important;color:#eee;"><tbody><tr><td bgcolor="#2b2b2b" style="padding:0;background:#2b2b2b !important;background-color:#2b2b2b !important;background-image:none !important;color:#eee;">${bodyHTML}</td></tr></tbody></table>`;
  }

  async function copyFormattedHTMLToClipboard(html) {
    const formattedHTML = solidFormattedClipboardHTML(html);
    const plainText = plainTextFromHTML(formattedHTML);

    if (
      navigator.clipboard &&
      window.isSecureContext &&
      window.ClipboardItem &&
      typeof navigator.clipboard.write === "function"
    ) {
      try {
        const item = new ClipboardItem({
          "text/html": new Blob([formattedHTML], { type: "text/html" }),
          "text/plain": new Blob([plainText], { type: "text/plain" })
        });
        await navigator.clipboard.write([item]);
        return "clipboard-item";
      } catch (error) {
        console.warn("P2K Upcoming Matches Analyzer: rich clipboard write failed", error);
      }
    }

    if (legacyCopyFormattedHTML(formattedHTML)) return "legacy-rich";

    throw new Error("Automatic formatted copy is unavailable.");
  }

  function setCopyButtonFeedback(button, success, message) {
    if (!button) return;
    const original = {
      html: button.innerHTML,
      title: button.title,
      ariaLabel: button.getAttribute("aria-label") || "Copy"
    };

    button.disabled = true;
    button.classList.remove("p2k-copy-success", "p2k-copy-error");
    button.innerHTML = `<span class="p2k-copy-icon" aria-hidden="true">${success ? "✓" : "!"}</span>`;
    button.title = message;
    button.setAttribute("aria-label", message);
    button.classList.add(success ? "p2k-copy-success" : "p2k-copy-error");

    window.setTimeout(() => {
      if (!button.isConnected) return;
      button.innerHTML = original.html;
      button.title = original.title;
      button.setAttribute("aria-label", original.ariaLabel);
      button.classList.remove("p2k-copy-success", "p2k-copy-error");
      button.disabled = false;
    }, 1800);
  }

  function openCopyChoice(payload) {
    pendingCopyPayload = payload;
    copyChoiceTitle.textContent = payload.label || "Choose copy format";
    copyPlainTextButton.hidden = !String(payload.plainText || "").trim();
    copyChoiceModal.hidden = false;
    copyChoiceModal.setAttribute("aria-hidden", "false");
    positionModalInVisibleViewport(copyChoiceModal);
    document.body.style.overflow = "hidden";
    copyFormattedButton.focus();
  }

  function closeCopyChoice() {
    copyChoiceModal.hidden = true;
    copyChoiceModal.setAttribute("aria-hidden", "true");
    pendingCopyPayload = null;
    if (copyModal.hidden && chartModal.hidden) document.body.style.overflow = "";
  }

  async function performPendingCopy(format) {
    const payload = pendingCopyPayload;
    if (!payload) return;

    const { html, plainText, button } = payload;
    closeCopyChoice();

    try {
      if (format === "formatted") {
        await copyFormattedHTMLToClipboard(html);
        setCopyButtonFeedback(button, true, "Formatted object copied");
      } else if (format === "plain") {
        await copyHTMLSourceToClipboard(plainText);
        setCopyButtonFeedback(button, true, "Plain text copied");
      } else {
        await copyHTMLSourceToClipboard(html);
        setCopyButtonFeedback(button, true, "HTML source copied");
      }
    } catch (error) {
      console.error("P2K Upcoming Matches Analyzer: copy failed", error);
      if (format === "html") {
        showManualCopyModal(html, "Copy HTML source manually");
      } else if (format === "plain") {
        showManualCopyModal(plainText, "Copy plain text manually");
      } else {
        showManualCopyModal(html, "Formatted copy blocked — copy the HTML source manually");
      }
      setCopyButtonFeedback(button, false, "Automatic copy blocked");
    }
  }

  function selectManualCopyText() {
    copyManualText.focus({ preventScroll: true });
    copyManualText.select();
    copyManualText.setSelectionRange(0, copyManualText.value.length);
  }

  function showManualCopyModal(text, title = "Copy HTML source manually") {
    copyModalTitle.textContent = title;
    copyManualText.value = text;
    copyModal.hidden = false;
    copyModal.setAttribute("aria-hidden", "false");
    positionModalInVisibleViewport(copyModal);
    document.body.style.overflow = "hidden";
    window.setTimeout(selectManualCopyText, 0);
  }

  function closeManualCopyModal() {
    copyModal.hidden = true;
    copyModal.setAttribute("aria-hidden", "true");
    copyManualText.value = "";
    if (copyChoiceModal.hidden && chartModal.hidden) document.body.style.overflow = "";
  }

  function applyRuleStyle(target, ruleStyle) {
    Array.from(ruleStyle || []).forEach(property => {
      target.style.setProperty(
        property,
        ruleStyle.getPropertyValue(property),
        ruleStyle.getPropertyPriority(property)
      );
    });
  }

  function inlineAuthoredStyles(sourceRoot, cloneRoot) {
    const sourceElements = [sourceRoot, ...sourceRoot.querySelectorAll("*")];
    const cloneElements = [cloneRoot, ...cloneRoot.querySelectorAll("*")];

    const processRules = rules => {
      Array.from(rules || []).forEach(rule => {
        if (rule.type === CSSRule.STYLE_RULE) {
          const selectors = String(rule.selectorText || "")
            .split(",")
            .map(selector => selector.trim())
            .filter(Boolean);

          sourceElements.forEach((sourceElement, index) => {
            const cloneElement = cloneElements[index];
            if (!cloneElement) return;

            const matches = selectors.some(selector => {
              try { return sourceElement.matches(selector); } catch (_) { return false; }
            });

            if (matches) applyRuleStyle(cloneElement, rule.style);
          });
          return;
        }

        if (rule.type === CSSRule.MEDIA_RULE) {
          if (window.matchMedia(rule.conditionText).matches) processRules(rule.cssRules);
          return;
        }

        if (typeof CSSRule.SUPPORTS_RULE !== "undefined" && rule.type === CSSRule.SUPPORTS_RULE) {
          processRules(rule.cssRules);
        }
      });
    };

    Array.from(document.styleSheets).forEach(styleSheet => {
      try { processRules(styleSheet.cssRules); } catch (_) { /* Cross-origin stylesheet. */ }
    });
  }

  function recruitmentPlainTextRange(recommendation) {
    const { lower, upper } = roundedRecruitmentRatingBounds(recommendation);
    if (Number.isFinite(lower) && Number.isFinite(upper)) {
      return lower < upper ? `${lower}–${upper}` : String(upper);
    }
    if (Number.isFinite(upper)) return `up to ${upper}`;
    if (Number.isFinite(lower)) return `${lower} or above`;
    return "any eligible rating";
  }

  function recruitmentRecapPlainText() {
    const nowTimestamp = Date.now() / 1000;
    const recapEndTimestamp = nowTimestamp + (10 * 24 * 60 * 60);
    const matches = state.matches
      .filter(match =>
        match.recruitmentRecommendation?.needsRecruitment &&
        match.p2kTeam?.locked === false &&
        Number.isFinite(match.startTimestamp) &&
        match.startTimestamp >= nowTimestamp &&
        match.startTimestamp <= recapEndTimestamp
      )
      .sort((a, b) => {
        if (a.isLeagueMatch !== b.isLeagueMatch) return a.isLeagueMatch ? -1 : 1;
        return a.startTimestamp - b.startTimestamp || a.name.localeCompare(b.name);
      });

    const lineForMatch = match => {
      const recommendation = match.recruitmentRecommendation;
      const count = recommendation.recruitCount;
      const playerWord = count === 1 ? "player" : "players";
      const opponent = String(match.opponentTeam?.name || "opponent").trim();
      const leaguePrefix = match.isLeagueMatch
        ? `${matchingLeagueAcronyms(match.name).join("/") || "League"}: `
        : "";
      return `${leaguePrefix}${count} ${playerWord} in range ${recruitmentPlainTextRange(recommendation)} needed vs ${opponent} @ ${match.url}${MODE.includeStartInRecruitText ? ` starts ${formatRecruitmentStartDate(match.startTimestamp)}` : ""}.`;
    };

    const sections = [];
    const leagueMatches = matches.filter(match => match.isLeagueMatch);
    const friendlyMatches = matches.filter(match => !match.isLeagueMatch);

    if (leagueMatches.length) {
      sections.push(`League matches\n${leagueMatches.map(lineForMatch).join("\n")}`);
    }
    if (friendlyMatches.length) {
      sections.push(`Friendly matches\n${friendlyMatches.map(lineForMatch).join("\n")}`);
    }

    return sections.join("\n\n");
  }

  function recruitmentRecapHTMLForClipboard() {
    if (!recruitmentRecap || recruitmentRecap.hidden) {
      throw new Error("The recruitment recap is unavailable.");
    }

    const clone = recruitmentRecap.cloneNode(true);
    inlineAuthoredStyles(recruitmentRecap, clone);

    const toggle = clone.querySelector(".p2k-recruitment-recap-toggle");
    if (toggle) {
      const title = document.createElement("div");
      title.className = "p2k-recruitment-recap-title";
      title.textContent = "Recruitment recap — next 10 days";
      toggle.replaceWith(title);
    }

    clone.querySelectorAll(
      ".p2k-recruitment-copy, .p2k-info-mark, .p2k-recruitment-recap-chevron"
    ).forEach(control => control.remove());

    const body = clone.querySelector(".p2k-recruitment-recap-body");
    if (body) {
      body.hidden = false;
      body.removeAttribute("hidden");
      body.style.removeProperty("display");
    }

    clone.style.setProperty("background", "#2b2b2b", "important");
    clone.style.setProperty("background-color", "#2b2b2b", "important");
    clone.style.setProperty("background-image", "none", "important");
    clone.style.setProperty("color", "#eee", "important");
    clone.style.setProperty("font-family", "Arial, Helvetica, sans-serif", "important");
    clone.style.setProperty("max-width", "760px", "important");

    return clone.outerHTML;
  }

  function bindRecruitmentRecapControls() {
    const toggle = recruitmentRecap.querySelector(".p2k-recruitment-recap-toggle");
    const body = recruitmentRecap.querySelector(".p2k-recruitment-recap-body");
    const copyButton = recruitmentRecap.querySelector(".p2k-recruitment-copy");

    toggle?.addEventListener("click", () => {
      state.recruitmentRecapExpanded = !state.recruitmentRecapExpanded;
      toggle.setAttribute("aria-expanded", String(state.recruitmentRecapExpanded));
      if (body) body.hidden = !state.recruitmentRecapExpanded;
    });

    copyButton?.addEventListener("click", () => {
      try {
        openCopyChoice({
          label: "Copy recruitment recap",
          html: recruitmentRecapHTMLForClipboard(),
          plainText: recruitmentRecapPlainText(),
          button: copyButton
        });
      } catch (error) {
        console.error("P2K Upcoming Matches Analyzer: recruitment recap copy preparation failed", error);
        setCopyButtonFeedback(copyButton, false, "Copy preparation failed");
      }
    });
  }

  function selectorTouchesCard(selector, card) {
    if (
      selector.includes(".p2k-copy-html") ||
      selector.includes(".p2k-detail-toggle") ||
      selector.includes(".p2k-chart-expand")
    ) return false;

    try {
      return Array.from(document.querySelectorAll(selector)).some(
        element => element === card || card.contains(element)
      );
    } catch (_) {
      return false;
    }
  }

  function scopedVignetteCSS(scopeId, card) {
    const originalScope = "#p2kUpcomingAnalyzer";
    const replacementScope = `#${scopeId}`;
    const output = [
      `${replacementScope}, ${replacementScope} * { box-sizing: border-box; }`,
      `${replacementScope} { width: 100%; max-width: 760px; color: #eee; font-family: Arial, Helvetica, sans-serif; }`
    ];

    const processRules = rules => {
      const renderedRules = [];

      Array.from(rules || []).forEach(rule => {
        if (rule.type === CSSRule.STYLE_RULE) {
          const selector = String(rule.selectorText || "");
          if (!selector.includes(originalScope)) return;

          const selectors = selector
            .split(",")
            .map(item => item.trim())
            .filter(item => item !== originalScope)
            .filter(item => selectorTouchesCard(item, card))
            .map(item => item.replaceAll(originalScope, replacementScope));

          if (selectors.length > 0) {
            renderedRules.push(`${selectors.join(", ")} { ${rule.style.cssText} }`);
          }
          return;
        }

        if (rule.type === CSSRule.MEDIA_RULE) {
          const nested = processRules(rule.cssRules);
          if (nested) renderedRules.push(`@media ${rule.conditionText} { ${nested} }`);
          return;
        }

        if (typeof CSSRule.SUPPORTS_RULE !== "undefined" && rule.type === CSSRule.SUPPORTS_RULE) {
          const nested = processRules(rule.cssRules);
          if (nested) renderedRules.push(`@supports ${rule.conditionText} { ${nested} }`);
        }
      });

      return renderedRules.join("\n");
    };

    Array.from(document.styleSheets).forEach(styleSheet => {
      try {
        const css = processRules(styleSheet.cssRules);
        if (css) output.push(css);
      } catch (error) {
        console.warn("P2K Upcoming Matches Analyzer: unable to include a stylesheet in copied HTML", error);
      }
    });

    return output.join("\n");
  }

  function vignetteHTMLForClipboard(button) {
    const card = button.closest(".p2k-card");
    if (!card) throw new Error("The match vignette could not be found.");

    const clone = card.cloneNode(true);

    /*
     * Inline styles before removing controls so the source and cloned element
     * trees retain identical traversal order.
     */
    inlineAuthoredStyles(card, clone);

    clone.querySelectorAll(
      ".p2k-copy-html, .p2k-detail-toggle, .p2k-chart-expand, .p2k-match-verification"
    ).forEach(control => control.remove());

    /*
     * Copied vignettes may be pasted onto light pages or forum posts. Force a
     * solid dark-grey card background in the copied payload only, while
     * retaining the live analyzer's colored accent border and typography.
     */
    clone.style.setProperty("background", "#2b2b2b", "important");
    clone.style.setProperty("background-color", "#2b2b2b", "important");
    clone.style.setProperty("background-image", "none", "important");

    const actions = clone.querySelector(".p2k-card-actions");
    if (actions && actions.children.length === 0) actions.remove();

    /* Include the original responsive rules under a unique wrapper scope. */

    const scopeId = `p2kCopiedVignette_${Date.now().toString(36)}_${Math.random().toString(36).slice(2, 8)}`;
    const css = scopedVignetteCSS(scopeId, card);

    return `<style>${css}</style><div id="${scopeId}">${clone.outerHTML}</div>`;
  }

  function renderResults() {
    if (!state.processed) return;

    renderRecruitmentRecap();
    renderPlayers();
    searchToolbar.hidden = false;

    const matches = filteredAndSortedMatches();
    const shownMatches = matches.slice(0, state.visibleCount);

    if (matches.length === 0) {
      const hasSearch = normalizedSearchText(matchSearchInput.value).length > 0;
      resultsBox.innerHTML = `<div class="p2k-empty">${
        hasSearch
          ? "No analyzed match corresponds to this search and the selected filters."
          : "No match corresponds to the selected filter."
      }</div>`;
      return;
    }

    let html = `
      <div class="p2k-result-summary">
        Showing ${Math.min(state.visibleCount, matches.length)} of ${matches.length} match${matches.length === 1 ? "" : "es"}${
          normalizedSearchText(matchSearchInput.value)
            ? ` matching “${escapeHTML(matchSearchInput.value.trim())}”`
            : ""
        }
      </div>
      ${retainedMatchNote() ? `<div class="p2k-warning">${escapeHTML(retainedMatchNote().trim())}</div>` : ""}
      ${shownMatches.map(cardHTML).join("")}
    `;

    if (shownMatches.length < matches.length) {
      html += `
        <div class="p2k-controls">
          <button id="p2kLoadMore" class="p2k-load-button" type="button">Load 5 more</button>
          <button id="p2kLoadAll" class="p2k-load-button p2k-secondary" type="button">Load all</button>
        </div>
      `;
    }

    if (state.failedCount > 0) {
      html += `
        <div class="p2k-warning">
          ${state.failedCount} match detail request${state.failedCount === 1 ? "" : "s"} could not be loaded and ${state.failedCount === 1 ? "was" : "were"} skipped.
        </div>
      `;
    }

    resultsBox.innerHTML = html;

    document.getElementById("p2kLoadMore")?.addEventListener("click", () => {
      state.visibleCount += PAGE_SIZE;
      renderResults();
    });

    document.getElementById("p2kLoadAll")?.addEventListener("click", () => {
      state.visibleCount = matches.length;
      renderResults();
    });

    if (MODE.includeCopy) {
    resultsBox.querySelectorAll(".p2k-copy-html").forEach(button => {
      button.addEventListener("click", () => {
        try {
          openCopyChoice({
            label: "Copy match vignette",
            html: vignetteHTMLForClipboard(button),
            button
          });
        } catch (error) {
          console.error("P2K Upcoming Matches Analyzer: vignette copy preparation failed", error);
          setCopyButtonFeedback(button, false, "Copy preparation failed");
        }
      });
    });
    }

    resultsBox.querySelectorAll(".p2k-detail-toggle").forEach(button => {
      button.addEventListener("click", () => {
        const matchKey = button.dataset.matchKey;
        if (!matchKey) return;

        if (state.expandedDetails.has(matchKey)) {
          state.expandedDetails.delete(matchKey);
        } else {
          state.expandedDetails.add(matchKey);
        }

        renderResults();
      });
    });

    resultsBox.querySelectorAll(".p2k-chart-expand").forEach(button => {
      button.addEventListener("click", () => {
        const matchKey = button.dataset.matchKey;
        if (!matchKey) return;
        const chartType = button.dataset.chartType || "distribution";
        openChartModal(matchKey, chartType, button);
      });
    });

    window.P2K_MATCH_HISTORY_UI?.hydrate?.(resultsBox, MODE.embeddedSingleMatch ? state.historyContext : null);
  }

  function uniqueRegistrationReferences(references) {
    const seen = new Set();
    return references.filter(reference => {
      const key = String(reference?.["@id"] || "");
      // Keep invalid references visible to the normal error path.
      if (!key) return true;
      if (seen.has(key)) return false;
      seen.add(key);
      return true;
    });
  }

  async function analyzeUpcomingMatches(options = {}) {
    const synchronized = options?.synchronized === true;
    if (state.processing) return;

    const controller = new AbortController();
    activeAnalysis = controller;
    const signal = controller.signal;

    state.processing = true;
    state.processed = false;
    state.matches = [];
    state.failedCount = 0;
    state.failedReferences = [];
    state.pendingReferences = [];
    state.failedDetails = [];
    state.registrationIndexFallback = false;
    state.visibleCount = PAGE_SIZE;
    state.expandedDetails.clear();
    state.recruitmentRecapExpanded = false;
    analyzeButton.disabled = true;
    analyzeButton.textContent = "Analyzing...";
    resultsBox.innerHTML = "";
    recruitmentRecap.hidden = true;
    recruitmentRecap.innerHTML = "";
    searchToolbar.hidden = true;
    showCancelButton();

    try {
      setStatus("Loading registration match list...", "working", 0);
      await allowScreenUpdate();

      /*
       * Always await a fresh club match index. It is the authoritative source
       * for whether a match is still in registration, so stale-while-revalidate
       * is intentionally disabled for this one request.
       */
      const listData = await loadJSON(MATCH_LIST_URL, signal, { networkOnly: true });
      const prioritizeMatchReferences =
        window.P2K_MATCH_PRIORITY?.prioritizeMatchReferences ||
        window.P2K_API_CLIENT?.prioritizeMatchReferences ||
        (values => [...(Array.isArray(values) ? values : [])]);
      if (!Array.isArray(listData?.registered)) throw new Error("Incomplete registration index.");
      const registrationMatches = prioritizeMatchReferences(uniqueRegistrationReferences(listData.registered));
      const total = registrationMatches.length;

      if (total === 0) {
        state.processed = true;
        setStatus(`No registration matches were found.${retainedMatchNote()}`, retainedMatchNote() ? "working" : "success", 100);
        renderResults();
        window.P2K_ANALYSIS_COORDINATOR?.complete?.("upcoming", { synchronized, failedCount: 0, processedAt: Date.now() });
        return;
      }

      // Feed the shared scheduler with the full detail reservoir. Public/fake OAuth
      // remains serial; real OAuth lets the server-side adaptive gateway determine
      // the safe concurrency instead of hard-coding one match at a time.
      let lastPaint = -Infinity;
      const detailBatch = await window.P2K_API_CLIENT.processPriority(
        registrationMatches,
        async reference => {
          if (signal.aborted) throw new CancellationError();
          return loadAnalyzedMatch(reference["@id"], signal, synchronized);
        },
        {
          signal,
          getKey: reference => String(reference?.["@id"] || ""),
          onProgress: progressState => {
            const done = progressState.settled;
            const now = performance.now();
            if (done !== total && now - lastPaint < 100) return;
            lastPaint = now;
            setStatus(`Processing match ${Math.min(done + 1, total)} of ${total}`, "working", total ? (done / total) * 100 : 100);
          }
        }
      );
      state.matches = detailBatch.succeeded
        .sort((a,b)=>a.index-b.index)
        .map(entry => entry.value)
        .filter(Boolean);
      detailBatch.failures.forEach(failure => {
        state.failedReferences.push(failure.item);
        state.failedDetails.push({ reference: failure.item, error: failure.error, phase: "Match detail" });
        console.warn("P2K Upcoming Matches Analyzer: skipped match", failure.item, failure.error);
      });
      state.pendingReferences = detailBatch.pending.map(entry => entry.item);
      state.failedCount = state.failedReferences.length;
      if (detailBatch.cancelled || signal.aborted) throw new CancellationError();
      progressBar.style.width = "100%";

      /*
       * Recheck the authoritative registration index at completion. A match
       * may start while a long analysis is processing its detail endpoints.
       */
      setStatus("Refreshing current registration status...", "working", 99);
      await allowScreenUpdate();
      let matchesRemovedAfterRefresh = 0;
      try {
        const finalListData = await loadJSON(MATCH_LIST_URL, signal, { networkOnly: true });
        if (!Array.isArray(finalListData?.registered)) throw new Error("Incomplete final registration index.");
        const currentRegisteredIDs = new Set(
          finalListData.registered
            .map(reference => String(reference?.["@id"] || ""))
            .filter(Boolean)
        );
        const previousMatchCount = state.matches.length;
        state.matches = state.matches.filter(match =>
          currentRegisteredIDs.has(String(match.raw?.["@id"] || match.cacheKey || ""))
        );
        state.failedReferences = state.failedReferences.filter(reference =>
          currentRegisteredIDs.has(String(reference?.["@id"] || ""))
        );
        state.pendingReferences = state.pendingReferences.filter(reference => currentRegisteredIDs.has(String(reference?.["@id"] || "")));
        state.failedDetails = state.failedDetails.filter(detail =>
          currentRegisteredIDs.has(String(detail?.reference?.["@id"] || detail?.url || ""))
        );
        state.failedCount = state.failedReferences.length;
        matchesRemovedAfterRefresh = previousMatchCount - state.matches.length;
      } catch (refreshError) {
        if (refreshError instanceof CancellationError) throw refreshError;
        state.failedDetails.push({
          error: refreshError,
          apiUrl: refreshError?.url || MATCH_LIST_URL,
          phase: "Final registration refresh",
          matchName: "Current registration match list"
        });
        console.warn("P2K Upcoming Matches Analyzer: final registration refresh failed", refreshError);
      }

      state.processed = true;
      const removalNote = matchesRemovedAfterRefresh > 0
        ? ` ${matchesRemovedAfterRefresh} match${matchesRemovedAfterRefresh === 1 ? "" : "es"} that left registration during processing ${matchesRemovedAfterRefresh === 1 ? "was" : "were"} removed.`
        : "";
      const pendingCount = state.pendingReferences.length;
      const requestFailureCount = state.failedDetails.length;
      const nonDetailFailureCount = Math.max(0, requestFailureCount - state.failedCount);
      setStatus(
        `Analysis ${pendingCount ? "paused" : "complete"}: ${state.matches.length} current registration match${state.matches.length === 1 ? "" : "es"} processed.${state.failedCount ? ` ${state.failedCount} match detail request${state.failedCount === 1 ? "" : "s"} failed.` : ""}${nonDetailFailureCount ? ` ${nonDetailFailureCount} additional API request${nonDetailFailureCount === 1 ? "" : "s"} failed.` : ""}${removalNote}${retainedMatchNote()}${pendingCount ? ` ${pendingCount} match details remain pending; resume to continue.` : ""}`,
        requestFailureCount ? "error" : pendingCount || retainedMatchNote() ? "working" : "success",
        pendingCount ? Math.max(0, (total - pendingCount) / total * 100) : 100
      );
      window.CLUB_ANALYSIS_FAILURE_UI?.attach?.(statusText, state.failedDetails, { title: "Upcoming Matches analysis failures" });
      renderResults();
      if (!pendingCount) window.P2K_ANALYSIS_COORDINATOR?.complete?.("upcoming", {
        synchronized,
        failedCount: state.failedCount,
        processedAt: Date.now()
      });
    } catch (error) {
      if (error instanceof CancellationError || signal.aborted) {
        state.processed = true;
        setStatus(
          `Processing cancelled: ${state.matches.length} match${state.matches.length === 1 ? "" : "es"} loaded.`,
          "working",
          null
        );
        renderResults();
      } else {
        console.error("P2K Upcoming Matches Analyzer", error);
        setStatus(`Unable to analyze matches: ${error.message || error}`, "error", null);
        window.CLUB_ANALYSIS_FAILURE_UI?.attach?.(statusText, [{ error, url: error?.url || MATCH_LIST_URL, phase: "Match list or analysis", matchName: "Upcoming matches analysis" }], { title: "Upcoming Matches analysis failure" });
      }
    } finally {
      if (activeAnalysis === controller) activeAnalysis = null;
      state.processing = false;
      if (state.failedReferences.length || state.pendingReferences.length) showRetryFailedButton();
      else hideCancelButton();
      analyzeButton.disabled = false;
      analyzeButton.textContent = MODE.embeddedSingleMatch ? (state.processed ? "Refresh upcoming matches" : "Analyze upcoming matches") : "Analyze";
    }
  }

  async function retryFailedMatches() {
    if (state.processing || !(state.failedReferences.length || state.pendingReferences.length)) return;
    const controller = new AbortController();
    activeAnalysis = controller;
    const signal = controller.signal;
    let retryReferences = uniqueRegistrationReferences([...state.failedReferences, ...state.pendingReferences]);
    state.processing = true;
    analyzeButton.disabled = true;
    showCancelButton();
    let lastPaint = -Infinity;
    try {
      // Do not retry matches that have already left registration.
      const list = await loadJSON(MATCH_LIST_URL, signal, { networkOnly: true });
      if (!Array.isArray(list?.registered)) throw new Error("Incomplete registration index.");
      const current = new Set(list.registered.map(reference => String(reference?.["@id"] || "")));
      retryReferences = retryReferences.filter(reference => current.has(String(reference?.["@id"] || "")));
      state.matches = state.matches.filter(match => current.has(String(match.raw?.["@id"] || match.cacheKey || "")));
      const batch = await window.P2K_API_CLIENT.processPriority(
        retryReferences,
        async reference => {
          return loadAnalyzedMatch(reference["@id"], signal);
        },
        {
          signal,
          getKey: (reference, index) => String(reference?.["@id"] || index),
          onProgress: progress => {
            const now = performance.now();
            if (progress.settled !== progress.total && now - lastPaint < 100) return;
            lastPaint = now;
            setStatus(`Retrying match details ${progress.settled} of ${progress.total}`, "working", progress.total ? progress.settled / progress.total * 100 : 100);
          }
        }
      );
      // Commit the actual settled identities, including when cancelled.
      const byKey = new Map(state.matches.map(match => [String(match.raw?.["@id"] || match.cacheKey || ""), match]));
      for (const entry of batch.succeeded) {
        const match = entry.value;
        if (match) byKey.set(String(match.raw?.["@id"] || match.cacheKey || ""), match);
      }
      state.matches = [...byKey.values()];
      state.failedReferences = batch.failures.map(entry => entry.item);
      state.failedDetails = batch.failures.map(entry => ({ reference: entry.item, error: entry.error, phase: "Retry match detail" }));
      state.pendingReferences = batch.pending.map(entry => entry.item);
      state.failedCount = state.failedReferences.length;
      state.processed = true;
      renderResults();
      const incomplete = state.failedCount + state.pendingReferences.length;
      setStatus(
        `Retry ${batch.cancelled || signal.aborted ? "cancelled" : incomplete ? "paused" : "complete"}: ${state.failedCount} failed, ${state.pendingReferences.length} pending. Loaded results retained.${retainedMatchNote()}`,
        state.failedCount ? "error" : incomplete || retainedMatchNote() ? "working" : "success",
        incomplete ? null : 100
      );
      window.CLUB_ANALYSIS_FAILURE_UI?.attach?.(statusText, state.failedDetails, { title: "Retry failures" });
    } catch (error) {
      // Original obligations remain intact if the authoritative refresh fails.
      renderResults();
      setStatus(signal.aborted ? "Retry cancelled. Previously loaded results were retained." : `Unable to retry match details: ${error.message || error}`, signal.aborted ? "working" : "error", null);
    } finally {
      if (activeAnalysis === controller) activeAnalysis = null;
      state.processing = false;
      analyzeButton.disabled = false;
      analyzeButton.textContent = MODE.embeddedSingleMatch ? (state.processed ? "Refresh upcoming matches" : "Analyze upcoming matches") : "Analyze";
      if (state.failedReferences.length || state.pendingReferences.length) showRetryFailedButton();
      else hideCancelButton();
    }
  }

  window.P2K_MATCH_HISTORY_SUMMARIZER = rawMatch => {
    const analysis = analyzeMatch(rawMatch);
    if (!analysis?.detailedAnalysis) return null;
    return {
      p2kName: analysis.p2kTeam?.name || "Promote to King",
      opponentName: analysis.opponentTeam?.name || "Opponent",
      p2kCount: analysis.p2kPlayerCount,
      opponentCount: analysis.opponentPlayerCount,
      minPlayers: analysis.minPlayers,
      p2kWinProbability: analysis.detailedAnalysis.p2kWinProbability
    };
  };

  window.__P2K_RECRUITMENT_HELPERS__ = {
    compareRecruitmentLineups,
    recruitmentTargetReached,
    buildRecruitmentRecommendation
  };

  installModalViewportListeners();

  chartModalClose.addEventListener("click", closeChartModal);

  chartModal.addEventListener("click", event => {
    if (event.target === chartModal) closeChartModal();
  });

  document.addEventListener("keydown", event => {
    if (event.key !== "Escape") return;
    if (copyChoiceModal && !copyChoiceModal.hidden) closeCopyChoice();
    else if (copyModal && !copyModal.hidden) closeManualCopyModal();
    else if (!chartModal.hidden) closeChartModal();
  });

  cancelButton.addEventListener("click", () => {
    if (cancelButton.dataset.p2kAction === "retry-failed") {
      void retryFailedMatches();
      return;
    }
    if (!state.processing || !activeAnalysis) return;
    cancelButton.disabled = true;
    cancelButton.textContent = "Cancelling...";
    activeAnalysis.abort();
  });

  // The single-match modal deliberately has no copy dialogs.
  if (MODE.includeCopy) {
    copyChoiceClose.addEventListener("click", closeCopyChoice);
    copyFormattedButton.addEventListener("click", () => performPendingCopy("formatted"));
    copyPlainTextButton.addEventListener("click", () => performPendingCopy("plain"));
    copyHTMLSourceButton.addEventListener("click", () => performPendingCopy("html"));
    copyChoiceModal.addEventListener("click", event => {
      if (event.target === copyChoiceModal) closeCopyChoice();
    });

    copyModalClose.addEventListener("click", closeManualCopyModal);
    copyModalCloseBottom.addEventListener("click", closeManualCopyModal);
    copySelectAll.addEventListener("click", selectManualCopyText);
    copyModal.addEventListener("click", event => {
      if (event.target === copyModal) closeManualCopyModal();
    });
  }


  function normalizeEmbeddedMatchReference(value) {
    const text = String(value || "").trim();
    if (!text) return null;
    const match = text.match(/(\d+)(?:\/?(?:[?#].*)?)?$/);
    return match ? match[1] : (/^\d+$/.test(text) ? text : null);
  }

  async function analyzeEmbeddedSingleMatch() {
    const requested = new URLSearchParams(window.location.search).get("match");
    const matchId = normalizeEmbeddedMatchReference(requested);
    if (!matchId) {
      state.processed = true;
      setStatus("No valid match ID was supplied.", "error", null);
      resultsBox.innerHTML = '<div class="p2k-empty">Unable to open detailed analysis because the match reference is missing or invalid.</div>';
      return;
    }
    const controller = new AbortController();
    activeAnalysis = controller;
    state.processing = true;
    state.processed = false;
    state.matches = [];
    state.failedCount = 0;
    state.visibleCount = 1;
    state.expandedDetails.clear();
    try {
      setStatus("Loading detailed match analysis…", "working", 12);
      const acquired = await window.P2K_API_CLIENT.jsonDetailed(`https://api.chess.com/pub/match/${encodeURIComponent(matchId)}`, {
        signal: controller.signal, cacheMode: "network-only", attempts: REQUEST_ATTEMPTS
      });
      const analyzedMatch = withMatchVerification(analyzeMatch(acquired.data), acquired);
      if (!analyzedMatch) throw new Error("The two match teams could not be identified.");
      state.historyContext = window.P2K_MATCH_HISTORY_UI?.createContext?.(matchId, acquired) || null;
      state.matches = [analyzedMatch];
      state.expandedDetails.add(analyzedMatch.cacheKey);
      state.processed = true;
      const includeLocked = root.querySelector('input[name="p2kLockFilter"][value="all"]');
      if (includeLocked) includeLocked.checked = true;
      const showAll = root.querySelector('input[name="p2kLockableFilter"][value="all"]');
      if (showAll) showAll.checked = true;
      const stale = acquired.cacheState === "STALE_IF_ERROR";
      setStatus(stale ? "Showing cached match data because the live refresh failed." : "Detailed match analysis loaded.", stale ? "working" : "success", 100);
      renderResults();
      if (!stale) window.setTimeout(() => { if (statusBox) statusBox.style.display = "none"; }, 250);
    } catch (error) {
      console.error("P2K embedded detailed match analysis", error);
      state.processed = true;
      setStatus(`Unable to analyze this match: ${window.P2K_API_CLIENT?.userMessage?.(error) || error.message || error}`, "error", null);
      resultsBox.innerHTML = '<div class="p2k-empty">Detailed match analysis could not be loaded.</div>';
    } finally {
      if (activeAnalysis === controller) activeAnalysis = null;
      state.processing = false;
    }
  }

  analyzeButton.addEventListener("click", () => { void analyzeUpcomingMatches(); });
  if (!MODE.embeddedSingleMatch) {
    window.P2K_ANALYSIS_COORDINATOR?.register?.("upcoming", {
      isBusy: () => state.processing,
      canRefresh: () => true,
      refresh: ({ synchronized = false } = {}) => analyzeUpcomingMatches({ synchronized })
    });
  }


  matchSearchInput.addEventListener("input", () => {
    clearSearchButton.disabled = matchSearchInput.value.length === 0;
    if (!state.processed) return;
    state.visibleCount = PAGE_SIZE;
    renderResults();
  });

  clearSearchButton.addEventListener("click", () => {
    if (!matchSearchInput.value) return;
    matchSearchInput.value = "";
    clearSearchButton.disabled = true;
    state.visibleCount = PAGE_SIZE;
    if (state.processed) renderResults();
    matchSearchInput.focus();
  });

  clearSearchButton.disabled = matchSearchInput.value.length === 0;

  upcomingMatchesTab?.addEventListener("click", () => setUpcomingSection("matches", false));
  upcomingPlayersTab?.addEventListener("click", () => setUpcomingSection("players", false));
  [upcomingMatchesTab, upcomingPlayersTab].filter(Boolean).forEach(tab => {
    tab.addEventListener("keydown", event => {
      if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
      event.preventDefault();
      const target = event.key === 'ArrowRight' || event.key === 'End' ? 'players' : 'matches';
      setUpcomingSection(target, true);
    });
  });

  playerSearchInput?.addEventListener("input", () => {
    if (clearPlayerSearchButton) clearPlayerSearchButton.disabled = playerSearchInput.value.length === 0;
    renderPlayers();
  });
  clearPlayerSearchButton?.addEventListener("click", () => {
    if (!playerSearchInput?.value) return;
    playerSearchInput.value = "";
    clearPlayerSearchButton.disabled = true;
    renderPlayers();
    playerSearchInput.focus();
  });
  playerSortSelect?.addEventListener("change", () => setPlayerSort(playerSortSelect.value));
  if (clearPlayerSearchButton && playerSearchInput) {
    clearPlayerSearchButton.disabled = playerSearchInput.value.length === 0;
  }

  root.querySelectorAll(
    'input[name="p2kLockFilter"], input[name="p2kSortMode"], input[name="p2kLockableFilter"]'
  ).forEach(input => {
    input.addEventListener("change", () => {
      if (!state.processed) return;
      state.visibleCount = PAGE_SIZE;
      renderResults();
    });
  });

  if (MODE.embeddedSingleMatch) void analyzeEmbeddedSingleMatch();
})();
