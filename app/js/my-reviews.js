(() => {
  const root = document.querySelector("#my-reviews-root");
  const configEl = document.querySelector("#my-reviews-config");
  if (!root || !configEl) return;

  let config;
  try {
    config = JSON.parse(configEl.textContent || "{}");
  } catch {
    return;
  }

  const csrfToken = typeof config.csrfToken === "string" ? config.csrfToken : "";
  let reviews = Array.isArray(config.reviews) ? [...config.reviews] : [];
  let onlyWithText = Boolean(config.onlyWithText);
  const hasLoadError = Boolean(config.loadError);

  const listEl = document.querySelector("#my-reviews-list");
  const emptyEl = document.querySelector("#my-reviews-empty");
  const emptyTitleEl = document.querySelector("#my-reviews-empty-title");
  const emptyDescEl = document.querySelector("#my-reviews-empty-desc");
  const sortSelect = document.querySelector("#my-reviews-sort");
  const filterAllBtn = document.querySelector("#filter-all-reviews");
  const filterTextBtn = document.querySelector("#filter-text-reviews");
  const noticeEl = document.querySelector("#my-reviews-notice");
  const errorEl = document.querySelector("#my-reviews-error");

  const statTotalEl = document.querySelector("#stat-total-reviews");
  const statTextEl = document.querySelector("#stat-text-reviews");
  const statAvgEl = document.querySelector("#stat-avg-rating");

  const editDialog = document.querySelector("#edit-review-dialog");
  const editForm = document.querySelector("#edit-review-form");
  const editCloseBtn = document.querySelector("#edit-review-close");
  const editCancelBtn = document.querySelector("#edit-review-cancel");
  const editSaveBtn = document.querySelector("#edit-review-save");
  const editMovieIdInput = document.querySelector("#edit-review-movie-id");
  const editMovieTitleEl = document.querySelector("#edit-review-movie-title");
  const editRatingNumber = document.querySelector("#edit-review-rating-number");
  const editRatingRange = document.querySelector("#edit-review-rating-range");
  const editTextarea = document.querySelector("#edit-review-textarea");
  const editCharCount = document.querySelector("#edit-review-char-count");
  const editErrorEl = document.querySelector("#edit-review-error");

  const deleteDialog = document.querySelector("#delete-review-dialog");
  const deleteTitleEl = document.querySelector("#delete-review-movie-title");
  const deleteErrorEl = document.querySelector("#delete-review-error");
  const deleteConfirmForm = document.querySelector("#delete-review-confirm-form");
  const deleteCancelBtn = document.querySelector("#delete-review-cancel");
  const deleteConfirmBtn = document.querySelector("#delete-review-confirm");

  const tr = typeof window.mmTr === "function" ? window.mmTr : (pl) => pl;
  const activeLocale = typeof window.mmLocale === "function" ? window.mmLocale() : "pl-PL";
  const activeLang = typeof window.mmLang === "function" ? window.mmLang() : "pl";
  const ratingFmt = new Intl.NumberFormat(activeLocale, { minimumFractionDigits: 1, maximumFractionDigits: 1 });
  const dateFmt = new Intl.DateTimeFormat(activeLocale, { day: "numeric", month: "short", year: "numeric", timeZone: "UTC" });

  let editingMovieId = null;
  let deletingMovieId = null;

  function showNotice(msg) {
    if (errorEl) errorEl.textContent = "";
    if (noticeEl) noticeEl.textContent = msg || "";
  }

  function showError(msg) {
    if (noticeEl) noticeEl.textContent = "";
    if (errorEl) errorEl.textContent = msg || "";
  }

  function syncRangeVisual(value) {
    if (!editRatingRange) return;
    editRatingRange.value = String(value);
    const pct = ((Number(editRatingRange.value) - 1) / 9) * 100;
    editRatingRange.style.setProperty("--rating-fill", `${pct}%`);
  }

  function updateCharCounter() {
    if (!editCharCount || !editTextarea) return;
    editCharCount.textContent = `${editTextarea.value.length} / 2000`;
  }

  function parseDraftRating() {
    if (!editRatingNumber) return null;
    const raw = editRatingNumber.value.trim();
    const num = Number(raw.replace(",", "."));
    if (!/^\d+(?:[.,]\d)?$/.test(raw) || !Number.isFinite(num) || num < 1 || num > 10) {
      return null;
    }
    return Math.round(num * 10) / 10;
  }

  function openEditModal(review) {
    if (!editDialog) return;
    editingMovieId = review.id;
    if (editMovieIdInput) editMovieIdInput.value = String(review.id);
    if (editMovieTitleEl) editMovieTitleEl.textContent = String(review.title || "");
    if (editRatingNumber) editRatingNumber.value = ratingFmt.format(Number(review.rating || 5.5));
    syncRangeVisual(Number(review.rating || 5.5));
    if (editTextarea) editTextarea.value = typeof review.review_text === "string" ? review.review_text : "";
    updateCharCounter();
    if (editErrorEl) editErrorEl.textContent = "";
    if (!editDialog.open) editDialog.showModal();
    editTextarea?.focus();
  }

  function openDeleteModal(review) {
    if (!deleteDialog) return;
    deletingMovieId = review.id;
    if (deleteTitleEl) deleteTitleEl.textContent = String(review.title || "");
    if (deleteErrorEl) deleteErrorEl.textContent = "";
    if (!deleteDialog.open) deleteDialog.showModal();
    deleteCancelBtn?.focus();
  }

  function compareDates(a, b, dir) {
    const da = a.createdAt ? Date.parse(a.createdAt) : 0;
    const db = b.createdAt ? Date.parse(b.createdAt) : 0;
    return (da - db) * dir;
  }

  function getFilteredAndSorted() {
    const sortVal = sortSelect?.value || "date_desc";
    const dir = sortVal.endsWith("_asc") ? 1 : -1;
    const base = onlyWithText
      ? reviews.filter((r) => typeof r.review_text === "string" && r.review_text.trim() !== "")
      : [...reviews];

    return base.sort((a, b) => {
      const diff = sortVal.startsWith("date_")
        ? compareDates(a, b, dir)
        : (Number(a.rating) - Number(b.rating)) * dir;
      return diff || String(a.title || "").localeCompare(String(b.title || ""), activeLang);
    });
  }

  function updateStats() {
    const total = reviews.length;
    const withText = reviews.filter((r) => typeof r.review_text === "string" && r.review_text.trim() !== "").length;
    const avg = total > 0
      ? reviews.reduce((sum, r) => sum + Number(r.rating || 0), 0) / total
      : null;

    if (statTotalEl) statTotalEl.textContent = String(total);
    if (statTextEl) statTextEl.textContent = String(withText);
    if (statAvgEl) statAvgEl.textContent = avg !== null ? ratingFmt.format(Math.round(avg * 10) / 10) : "—";
  }

  function updateFilterStyles() {
    if (filterAllBtn) {
      filterAllBtn.classList.toggle("action-primary", !onlyWithText);
      filterAllBtn.classList.toggle("action-outline", onlyWithText);
    }
    if (filterTextBtn) {
      filterTextBtn.classList.toggle("action-primary", onlyWithText);
      filterTextBtn.classList.toggle("action-outline", !onlyWithText);
    }
  }

  function renderList() {
    updateStats();
    updateFilterStyles();
    const visible = getFilteredAndSorted();

    if (!listEl || !emptyEl) return;
    listEl.replaceChildren();

    if (visible.length === 0) {
      listEl.hidden = true;
      if (hasLoadError) {
        emptyEl.hidden = true;
        return;
      }
      emptyEl.hidden = false;
      if (onlyWithText && reviews.length > 0) {
        if (emptyTitleEl) emptyTitleEl.textContent = tr("Brak recenzji z opisem", "No written reviews");
        if (emptyDescEl) {
          emptyDescEl.textContent = tr(
            "Przełącz na „Wszystkie” i kliknij „Edytuj recenzję”, aby dodać swoją opinię do ocenionych filmów.",
            'Switch to "All" and click "Edit review" to add your thoughts to rated movies.',
          );
        }
      } else {
        if (emptyTitleEl) emptyTitleEl.textContent = tr("Nie masz jeszcze żadnych recenzji", "You don't have any reviews yet");
        if (emptyDescEl) {
          emptyDescEl.textContent = tr(
            "Wybierz film z katalogu, wystaw ocenę i napisz swoją pierwszą recenzję.",
            "Pick a movie from the catalog, rate it, and write your first review.",
          );
        }
      }
      return;
    }

    emptyEl.hidden = true;
    listEl.hidden = false;

    for (const review of visible) {
      const li = document.createElement("li");
      li.className = "card-surface grid gap-3.5 rounded-2xl p-4 sm:grid-cols-[5.5rem_minmax(0,1fr)] sm:p-5";
      li.dataset.reviewMovieId = String(review.id);

      const posterWrap = document.createElement("div");
      posterWrap.className = "relative grid h-32 w-full place-items-center overflow-hidden rounded-xl bg-raised sm:h-32 sm:w-[5.5rem]";

      const fallback = document.createElement("span");
      fallback.className = "grid justify-items-center text-center text-xs text-muted";
      const svg = document.createElementNS("http://www.w3.org/2000/svg", "svg");
      svg.setAttribute("class", "icon mb-0.5 size-6 text-accent");
      svg.setAttribute("aria-hidden", "true");
      const use = document.createElementNS("http://www.w3.org/2000/svg", "use");
      use.setAttribute("href", "#icon-film");
      svg.append(use);
      fallback.append(svg, tr("Brak plakatu", "No poster"));

      const img = document.createElement("img");
      img.alt = "";
      img.width = 120;
      img.height = 160;
      img.loading = "lazy";
      img.decoding = "async";
      img.className = "movie-poster";
      if (typeof showMoviePoster === "function") {
        showMoviePoster(img, fallback, review.poster || null);
      } else if (review.poster) {
        img.src = review.poster;
        fallback.hidden = true;
      } else {
        img.hidden = true;
      }
      posterWrap.append(fallback, img);

      const body = document.createElement("div");
      body.className = "flex min-w-0 flex-col";

      const topRow = document.createElement("div");
      topRow.className = "flex flex-wrap items-start justify-between gap-2";

      const titleCol = document.createElement("div");
      titleCol.className = "min-w-0";

      const h2 = document.createElement("h2");
      h2.className = "text-lg font-bold leading-snug wrap-anywhere lg:text-xl";
      const link = document.createElement("a");
      link.href = `movie.php?id=${encodeURIComponent(String(review.id))}`;
      link.className = "hover:underline";
      link.textContent = String(review.title || "");
      h2.append(link);
      titleCol.append(h2);

      if (review.meta) {
        const meta = document.createElement("p");
        meta.className = "mt-0.5 text-xs text-muted lg:text-sm";
        meta.textContent = String(review.meta);
        titleCol.append(meta);
      }

      const ratingBadge = document.createElement("strong");
      ratingBadge.className = "rounded-xl bg-selected px-3 py-1.5 text-base font-bold whitespace-nowrap text-match tabular-nums lg:text-lg";
      ratingBadge.textContent = `${ratingFmt.format(Number(review.rating))} / 10`;

      topRow.append(titleCol, ratingBadge);

      const textBox = document.createElement("div");
      textBox.className = "mt-3 rounded-xl border border-line/70 bg-page/55 px-3.5 py-2.5 text-sm";
      const textP = document.createElement("p");
      if (typeof review.review_text === "string" && review.review_text.trim() !== "") {
        textP.className = "leading-relaxed text-ink whitespace-pre-line wrap-anywhere";
        textP.textContent = review.review_text.trim();
      } else {
        textP.className = "italic text-muted";
        textP.textContent = tr(
          "Brak tekstu recenzji — kliknij „Edytuj recenzję”, aby dopisać swoją opinię.",
          'No review text yet — click "Edit review" to add your thoughts.',
        );
      }
      textBox.append(textP);

      const bottomRow = document.createElement("div");
      bottomRow.className = "mt-3 flex flex-wrap items-center justify-between gap-2.5";

      const dateEl = document.createElement("time");
      dateEl.className = "text-xs text-muted";
      if (review.createdAt && Number.isFinite(Date.parse(review.createdAt))) {
        dateEl.dateTime = review.createdAt;
        dateEl.textContent = dateFmt.format(new Date(review.createdAt));
      }

      const actions = document.createElement("div");
      actions.className = "flex flex-wrap items-center gap-2";

      const editBtn = document.createElement("button");
      editBtn.type = "button";
      editBtn.className = "action action-primary min-h-10 px-3.5 text-sm";
      editBtn.textContent = tr("Edytuj recenzję", "Edit review");
      editBtn.addEventListener("click", () => openEditModal(review));

      const delBtn = document.createElement("button");
      delBtn.type = "button";
      delBtn.className = "action action-outline min-h-10 px-3 text-sm text-error";
      delBtn.textContent = tr("Usuń", "Delete");
      delBtn.addEventListener("click", () => openDeleteModal(review));

      actions.append(editBtn, delBtn);
      bottomRow.append(dateEl, actions);

      body.append(topRow, textBox, bottomRow);
      li.append(posterWrap, body);
      listEl.append(li);
    }
  }

  if (sortSelect) {
    sortSelect.addEventListener("change", () => renderList());
  }

  if (filterAllBtn) {
    filterAllBtn.addEventListener("click", (event) => {
      event.preventDefault();
      onlyWithText = false;
      renderList();
    });
  }

  if (filterTextBtn) {
    filterTextBtn.addEventListener("click", (event) => {
      event.preventDefault();
      onlyWithText = true;
      renderList();
    });
  }

  if (editRatingRange) {
    editRatingRange.addEventListener("input", () => {
      const val = Number(editRatingRange.value);
      if (editRatingNumber) editRatingNumber.value = ratingFmt.format(val);
      syncRangeVisual(val);
    });
  }

  if (editRatingNumber) {
    editRatingNumber.addEventListener("input", () => {
      const parsed = parseDraftRating();
      if (parsed !== null) syncRangeVisual(parsed);
    });
  }

  if (editTextarea) {
    editTextarea.addEventListener("input", updateCharCounter);
  }

  if (editCloseBtn && editDialog) editCloseBtn.addEventListener("click", () => editDialog.close());
  if (editCancelBtn && editDialog) editCancelBtn.addEventListener("click", () => editDialog.close());

  if (editForm) {
    editForm.addEventListener("submit", async (event) => {
      event.preventDefault();
      if (editingMovieId === null) return;

      const parsedRating = parseDraftRating();
      if (parsedRating === null) {
        if (editErrorEl) {
          editErrorEl.textContent = tr(
            "Wpisz ocenę od 1,0 do 10,0 z dokładnością do 0,1.",
            "Enter a rating from 1.0 to 10.0 in 0.1 increments.",
          );
        }
        editRatingNumber?.focus();
        return;
      }

      const reviewText = editTextarea ? editTextarea.value.trim() : "";
      if (reviewText.length > 2000) {
        if (editErrorEl) {
          editErrorEl.textContent = tr(
            "Recenzja może mieć maksymalnie 2000 znaków.",
            "Review can be at most 2000 characters long.",
          );
        }
        editTextarea?.focus();
        return;
      }

      if (editSaveBtn) editSaveBtn.disabled = true;
      if (editErrorEl) editErrorEl.textContent = "";

      const formData = new FormData();
      formData.set("csrf_token", csrfToken);
      formData.set("movie_id", String(editingMovieId));
      formData.set("rating", parsedRating.toFixed(1));
      formData.set("review_text", reviewText);

      try {
        const response = await fetch("rate_movie.php", {
          method: "POST",
          body: formData,
          headers: {
            Accept: "application/json",
            "X-Requested-With": "XMLHttpRequest",
          },
        });
        const data = await response.json().catch(() => null);
        if (response.status === 401 || (response.status === 403 && Boolean(data?.redirect || data?.login_url))) {
          location.assign(data?.redirect || data?.login_url || "login.php");
          return;
        }
        if (response.status === 403) {
          if (editErrorEl) {
            editErrorEl.textContent = data?.error || "Sesja formularza wygasła. Odśwież stronę i spróbuj ponownie.";
          }
          return;
        }
        if (!response.ok || !data?.ok) {
          if (editErrorEl) editErrorEl.textContent = data?.error || tr("Nie udało się zapisać zmian.", "Could not save changes.");
          return;
        }

        const idx = reviews.findIndex((r) => Number(r.id) === Number(editingMovieId));
        if (idx !== -1) {
          reviews[idx].rating = Number(data.rating ?? parsedRating);
          reviews[idx].review_text = typeof data.review_text === "string" && data.review_text.trim() !== ""
            ? data.review_text.trim()
            : null;
        }

        editDialog?.close();
        showNotice(data.message || tr("Zapisano zmiany w recenzji.", "Review changes saved."));
        renderList();
      } catch {
        if (editErrorEl) editErrorEl.textContent = tr("Błąd połączenia z serwerem. Spróbuj ponownie.", "Server connection error. Please try again.");
      } finally {
        if (editSaveBtn) editSaveBtn.disabled = false;
      }
    });
  }

  if (deleteCancelBtn && deleteDialog) {
    deleteCancelBtn.addEventListener("click", () => deleteDialog.close());
  }

  if (deleteConfirmForm) {
    deleteConfirmForm.addEventListener("submit", async (event) => {
      event.preventDefault();
      if (deletingMovieId === null) return;

      if (deleteConfirmBtn) deleteConfirmBtn.disabled = true;
      if (deleteErrorEl) deleteErrorEl.textContent = "";

      const formData = new FormData();
      formData.set("csrf_token", csrfToken);
      formData.set("movie_id", String(deletingMovieId));

      try {
        const response = await fetch("delete_rating.php", {
          method: "POST",
          body: formData,
          headers: {
            Accept: "application/json",
            "X-Requested-With": "XMLHttpRequest",
          },
        });
        const data = await response.json().catch(() => null);
        if (response.status === 401 || (response.status === 403 && Boolean(data?.redirect || data?.login_url))) {
          location.assign(data?.redirect || data?.login_url || "login.php");
          return;
        }
        if (response.status === 403) {
          if (deleteErrorEl) {
            deleteErrorEl.textContent = data?.error || "Sesja formularza wygasła. Odśwież stronę i spróbuj ponownie.";
          }
          return;
        }
        if (!response.ok || !data?.ok) {
          if (deleteErrorEl) deleteErrorEl.textContent = data?.error || tr("Nie udało się usunąć recenzji.", "Could not delete the review.");
          return;
        }

        reviews = reviews.filter((r) => Number(r.id) !== Number(deletingMovieId));
        deleteDialog?.close();
        showNotice(tr("Usunięto recenzję.", "Review deleted."));
        renderList();
      } catch {
        if (deleteErrorEl) deleteErrorEl.textContent = tr("Błąd połączenia z serwerem. Spróbuj ponownie.", "Server connection error. Please try again.");
      } finally {
        if (deleteConfirmBtn) deleteConfirmBtn.disabled = false;
      }
    });
  }

  renderList();
})();
