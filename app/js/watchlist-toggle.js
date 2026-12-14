(() => {
  const tr = typeof window.mmTr === "function" ? window.mmTr : (pl) => pl;

  function getCsrfToken() {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute("content") || "" : "";
  }

  function updateButtonState(btn, inWatchlist) {
    const title = btn.dataset.movieTitle || "";
    btn.setAttribute("aria-pressed", inWatchlist ? "true" : "false");
    btn.dataset.inWatchlist = inWatchlist ? "1" : "0";

    const useEl = btn.querySelector("svg use");
    if (useEl) {
      useEl.setAttribute("href", inWatchlist ? "#icon-bookmark-filled" : "#icon-bookmark");
    }

    const labelEl = btn.querySelector("[data-watchlist-label]");
    if (labelEl) {
      labelEl.textContent = inWatchlist
        ? tr("Na liście do obejrzenia", "In watchlist")
        : tr("Dodaj do obejrzenia", "Add to watchlist");
    }

    const actionText = inWatchlist
      ? tr("Usuń z listy do obejrzenia", "Remove from watchlist")
      : tr("Dodaj do listy do obejrzenia", "Add to watchlist");
    btn.title = actionText;
    btn.setAttribute("aria-label", title ? `${actionText}: ${title}` : actionText);

    if (btn.dataset.watchlistVariant === "button") {
      btn.classList.toggle("border-accent", inWatchlist);
      btn.classList.toggle("bg-selected", inWatchlist);
      btn.classList.toggle("text-focus", inWatchlist);
    }
  }

  function syncAllButtons(movieId, inWatchlist) {
    const selector = `[data-watchlist-toggle][data-movie-id="${CSS.escape(String(movieId))}"]`;
    document.querySelectorAll(selector).forEach((btn) => {
      updateButtonState(btn, inWatchlist);
    });
  }

  function updateStatusHint(btn, message, isError = false) {
    const targetId = btn.dataset.watchlistStatusTarget;
    if (!targetId) return;
    const statusEl = document.getElementById(targetId);
    if (!statusEl) return;
    statusEl.textContent = message;
    statusEl.classList.remove("text-muted", "text-match", "text-error");
    statusEl.classList.add(isError ? "text-error" : "text-match");
  }

  document.addEventListener("click", async (event) => {
    const btn = event.target.closest("[data-watchlist-toggle]");
    if (!btn || btn.disabled) return;

    event.preventDefault();
    event.stopPropagation();

    const movieId = Number.parseInt(btn.dataset.movieId || "", 10);
    if (!Number.isInteger(movieId) || movieId <= 0) return;

    const csrfToken = getCsrfToken();
    const prevState = btn.dataset.inWatchlist === "1" || btn.getAttribute("aria-pressed") === "true";

    btn.disabled = true;
    try {
      const response = await fetch("api/watchlist.php", {
        method: "POST",
        headers: {
          "Content-Type": "application/json",
          Accept: "application/json",
          "X-Requested-With": "XMLHttpRequest",
          "X-CSRF-Token": csrfToken,
        },
        body: JSON.stringify({
          csrf_token: csrfToken,
          action: "toggle",
          movie_id: movieId,
        }),
      });

      const data = await response.json().catch(() => null);
      if (response.status === 401) {
        location.assign(data?.login_url || "login.php");
        return;
      }

      if (!response.ok || !data?.ok) {
        updateStatusHint(btn, data?.error || tr("Nie udało się zapisać zmiany.", "Could not save changes."), true);
        updateButtonState(btn, prevState);
        return;
      }

      const nextState = Boolean(data.in_watchlist);
      syncAllButtons(movieId, nextState);
      updateStatusHint(
        btn,
        data.message || (
          nextState
            ? tr("Dodano do listy do obejrzenia.", "Added to watchlist.")
            : tr("Usunięto z listy do obejrzenia.", "Removed from watchlist.")
        ),
        false,
      );
      document.dispatchEvent(new CustomEvent("moviematch:watchlist-changed", {
        detail: { movieId, inWatchlist: nextState, watchlistCount: data.watchlist_count },
      }));
    } catch {
      updateStatusHint(btn, tr("Błąd połączenia z serwerem. Spróbuj ponownie.", "Server connection error. Please try again."), true);
      updateButtonState(btn, prevState);
    } finally {
      btn.disabled = false;
    }
  });
})();
