(() => {
  "use strict";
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

  // An absent, zero or invalid rating is not an aligned player.
  function ratingValue(player) {
    const raw = player?.rating;
    if (typeof raw !== "number" && (typeof raw !== "string" || !raw.trim())) return null;
    const value = Number(raw);
    return Number.isFinite(value) && value > 0 ? value : null;
  }

  function ratedPlayers(team, bounds = null) {
    return players(team)
      .map(player => {
        const rating = ratingValue(player);
        if (rating === null) return null;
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


  function pairedLineup(ownTeam, opponentTeam, bounds, maxPlayers) {
    const ownEligible = ratedPlayers(ownTeam, bounds).map(p=>p.rating);
    const opponentEligible = ratedPlayers(opponentTeam, bounds).map(p=>p.rating);
    const boardCount = Math.min(maxPlayers, ownEligible.length, opponentEligible.length);
    const own = ownEligible.slice(0, boardCount), opponent = opponentEligible.slice(0, boardCount);
    const probabilities = matchOutcomeProbabilities(own.map((rating,i)=>eloExpectedScore(rating,opponent[i])));
    return {ownEligible,opponentEligible,boardCount,own,opponent,probabilities};
  }
  globalThis.P2K_MATCH_LINEUP_MODEL=Object.freeze({numericSetting,ratingBounds,minimumTeamPlayers,maximumTeamPlayers,players,ratingValue,ratedPlayers,selectedLineupRatings,eloExpectedScore,matchOutcomeProbabilities,pairedLineup});
})();
