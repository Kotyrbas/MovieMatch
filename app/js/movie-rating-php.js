const movieRating = document.querySelector("#movie-rating");
const movieRatingValue = document.querySelector("#movie-rating-value");
const movieRatingAction = document.querySelector("#movie-rating-action");
const movieRatingHint = document.querySelector("#movie-rating-hint");
const ratingDialog = document.querySelector("#rating-dialog");
const ratingTitle = document.querySelector("#rating-title");
const ratingMovieTitle = document.querySelector("#rating-movie-title");
const ratingForm = document.querySelector("#rating-form");
const ratingNumber = document.querySelector("#rating-number");
const ratingRange = document.querySelector("#rating-range");
const ratingError = document.querySelector("#rating-error");
const ratingStatus = document.querySelector("#rating-status");
const ratingSave = document.querySelector("#rating-save");
const ratingCancel = document.querySelector("#rating-cancel");
const ratingClose = document.querySelector("#rating-close");
const ratingReviewInput = document.querySelector("#rating-review-text");
const ratingReviewCharCount = document.querySelector("#rating-review-char-count");
const movieReviewBox = document.querySelector("#movie-review-box");
const movieReviewValue = document.querySelector("#movie-review-value");
const ratingFormat = new Intl.NumberFormat(
  typeof window.mmLocale === "function" ? window.mmLocale() : "pl-PL",
  { minimumFractionDigits: 1, maximumFractionDigits: 1 },
);

if (movieRatingAction && ratingDialog && ratingForm) {
  const tr = typeof window.mmTr === "function" ? window.mmTr : (pl) => pl;
  const initialRaw = movieRatingAction.dataset.userRating;
  let savedRating = initialRaw ? Number(initialRaw) : null;
  if (!Number.isFinite(savedRating) || savedRating < 1 || savedRating > 10) {
    savedRating = null;
  }
  let savedReview = ratingReviewInput ? ratingReviewInput.value : "";
  let saveRequest = null;

  function updateReviewCharCount() {
    if (!ratingReviewCharCount || !ratingReviewInput) return;
    const maxLen = ratingReviewInput.maxLength > 0 ? ratingReviewInput.maxLength : 2000;
    ratingReviewCharCount.textContent = `${ratingReviewInput.value.length} / ${maxLen}`;
  }

  function showSavedRating(value, reviewText) {
    savedRating = value;
    movieRatingAction.dataset.userRating = value == null ? "" : value.toFixed(1);
    movieRating.hidden = value == null;
    movieRatingValue.textContent = value == null ? "" : `${ratingFormat.format(value)} / 10`;
    movieRatingAction.textContent = value == null ? tr("Oceń film", "Rate movie") : tr("Edytuj ocenę", "Edit rating");
    if (reviewText !== undefined) {
      const clean = typeof reviewText === "string" ? reviewText.trim() : "";
      savedReview = clean;
      if (movieReviewBox && movieReviewValue) {
        movieReviewValue.textContent = clean;
        movieReviewBox.hidden = clean === "";
      }
      if (ratingReviewInput) ratingReviewInput.value = clean;
      updateReviewCharCount();
    }
  }

  function setHint(message, tone = "muted") {
    movieRatingHint.textContent = message;
    movieRatingHint.classList.remove("text-muted", "text-error", "text-match");
    if (tone === "error") movieRatingHint.classList.add("text-error");
    else if (tone === "match") movieRatingHint.classList.add("text-match");
    else movieRatingHint.classList.add("text-muted");
  }

  function setRatingStatus(message, tone = "muted") {
    if (!ratingStatus) return;
    ratingStatus.textContent = message;
    ratingStatus.classList.remove("text-muted", "text-error", "text-match");
    if (tone === "error") ratingStatus.classList.add("text-error");
    else if (tone === "match") ratingStatus.classList.add("text-match");
    else ratingStatus.classList.add("text-muted");
  }

  function syncRatingRange(value) {
    ratingRange.value = value;
    const percentage = ((ratingRange.valueAsNumber - 1) / 9) * 100;
    ratingRange.style.setProperty("--rating-fill", `${percentage}%`);
    ratingRange.setAttribute("aria-valuetext", ratingFormat.format(value));
  }

  function showRatingError(message) {
    ratingError.textContent = message;
    if (message) ratingNumber.setAttribute("aria-invalid", "true");
    else ratingNumber.removeAttribute("aria-invalid");
    ratingSave.disabled = Boolean(message || saveRequest);
  }

  function validateRating() {
    const entered = ratingNumber.value.trim();
    const value = Number(entered.replace(",", "."));

    if (!entered) {
      showRatingError(tr("Wpisz ocenę.", "Enter a rating."));
    } else if (!/^\d+(?:[.,]\d)?$/.test(entered) || value < 1 || value > 10) {
      showRatingError(
        tr(
          "Wpisz ocenę od 1,0 do 10,0 z dokładnością do 0,1.",
          "Enter a rating from 1.0 to 10.0 in 0.1 increments.",
        ),
      );
    } else {
      syncRatingRange(value);
      showRatingError("");
      return value;
    }
    return null;
  }

  function setRatingDraft(value) {
    syncRatingRange(value);
    ratingNumber.value = ratingFormat.format(value);
    setRatingStatus("");
    showRatingError("");
  }

  function setRatingBusy(busy) {
    ratingNumber.disabled = busy;
    ratingRange.disabled = busy;
    if (ratingReviewInput) ratingReviewInput.disabled = busy;
    ratingSave.disabled = busy;
  }

  function closeRatingDialog() {
    saveRequest?.abort();
    saveRequest = null;
    if (ratingDialog.open) ratingDialog.close();
    movieRatingAction.focus();
  }

  movieRatingAction.addEventListener("click", () => {
    ratingTitle.textContent = movieRatingAction.textContent;
    ratingMovieTitle.textContent = movieRatingAction.dataset.movieTitle || "";
    setRatingBusy(false);
    setRatingDraft(savedRating ?? 5.5);
    if (ratingReviewInput) {
      ratingReviewInput.value = savedReview;
      updateReviewCharCount();
    }
    ratingDialog.showModal();
    ratingNumber.select();
  });

  ratingNumber.addEventListener("input", () => {
    setRatingStatus("");
    validateRating();
  });

  if (ratingReviewInput) {
    ratingReviewInput.addEventListener("input", () => {
      setRatingStatus("");
      updateReviewCharCount();
    });
  }

  ratingNumber.addEventListener("keydown", (event) => {
    if (event.key !== "ArrowUp" && event.key !== "ArrowDown") return;
    event.preventDefault();
    const step = event.key === "ArrowUp" ? 1 : -1;
    const ticks = Math.round(ratingRange.valueAsNumber * 10) + step;
    setRatingDraft(Math.min(100, Math.max(10, ticks)) / 10);
  });

  ratingRange.addEventListener("input", () => setRatingDraft(ratingRange.valueAsNumber));

  ratingForm.addEventListener("submit", async (event) => {
    event.preventDefault();
    if (saveRequest) return;

    const value = validateRating();
    if (value == null) {
      ratingNumber.focus();
      return;
    }

    const formData = new FormData(ratingForm);
    formData.set("rating", value.toFixed(1));

    const request = new AbortController();
    saveRequest = request;
    ratingCancel.focus();
    setRatingBusy(true);
    setRatingStatus(tr("Zapisywanie oceny…", "Saving rating…"), "muted");

    try {
      const response = await fetch(ratingForm.getAttribute("action") || "rate_movie.php", {
        method: "POST",
        body: formData,
        signal: request.signal,
        headers: {
          Accept: "application/json",
          "X-Requested-With": "XMLHttpRequest",
        },
      });

      const data = await response.json().catch(() => null);
      if (request.signal.aborted) return;

      if (response.status === 401) {
        location.assign(data?.login_url || "login.php");
        return;
      }

      if (!response.ok || !data?.ok) {
        throw new Error(
          data?.error || tr("Nie udało się zapisać oceny. Spróbuj ponownie.", "Could not save rating. Please try again."),
        );
      }

      const confirmedRating = Number(data.rating);
      const nextReview = Object.prototype.hasOwnProperty.call(data, "review_text")
        ? (data.review_text ?? "")
        : (ratingReviewInput ? ratingReviewInput.value : undefined);
      showSavedRating(Number.isFinite(confirmedRating) ? confirmedRating : value, nextReview);
      setRatingStatus("", "match");
      setHint(data.message || tr("Zapisano ocenę.", "Rating saved."), "match");
      saveRequest = null;
      closeRatingDialog();
    } catch (error) {
      if (request.signal.aborted) return;
      saveRequest = null;
      setRatingBusy(false);
      setRatingStatus(
        error instanceof Error && error.message
          ? error.message
          : tr("Nie udało się zapisać oceny. Spróbuj ponownie.", "Could not save rating. Please try again."),
        "error",
      );
      ratingSave.focus();
    }
  });

  ratingCancel.addEventListener("click", closeRatingDialog);
  ratingClose.addEventListener("click", closeRatingDialog);
  ratingDialog.addEventListener("cancel", (event) => {
    event.preventDefault();
    closeRatingDialog();
  });

  ratingDialog.addEventListener("keydown", (event) => {
    if (event.key !== "Tab") return;
    const controls = [...ratingDialog.querySelectorAll("button:not(:disabled), input:not(:disabled), textarea:not(:disabled)")];
    if (!controls.length) return;
    const first = controls[0];
    const last = controls.at(-1);
    if (event.shiftKey && document.activeElement === first) {
      event.preventDefault();
      last.focus();
    } else if (!event.shiftKey && document.activeElement === last) {
      event.preventDefault();
      first.focus();
    }
  });
}
