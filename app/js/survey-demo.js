const demoSurveyStorageKey = "moviematch:demo-survey";

function hasCompletedDemoSurvey() {
  try {
    return JSON.parse(localStorage.getItem(demoSurveyStorageKey))?.is_completed === 1;
  } catch {
    return false;
  }
}

function completeDemoSurvey(genreIds, movieResponses) {
  localStorage.setItem(demoSurveyStorageKey, JSON.stringify({
    is_completed: 1,
    completed_at: new Date().toISOString(),
    genre_ids: genreIds,
    movie_responses: movieResponses,
  }));
}
