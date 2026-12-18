(() => {
  const root = document.querySelector("#friends-root");
  const configEl = document.querySelector("#friends-config");
  if (!root || !configEl) return;

  let config;
  try {
    config = JSON.parse(configEl.textContent || "{}");
  } catch {
    return;
  }

  const tr = typeof window.mmTr === "function"
    ? window.mmTr
    : (pl, _en, params) => {
        if (!params) return pl;
        let text = pl;
        for (const [k, v] of Object.entries(params)) text = text.replaceAll(`:${k}`, String(v));
        return text;
      };

  const csrfToken = typeof config.csrfToken === "string" ? config.csrfToken : "";
  const addForm = document.querySelector("#friend-add-form");
  const input = document.querySelector("#friend-identifier-input");
  const noticeEl = document.querySelector("#friends-notice");
  const errorEl = document.querySelector("#friends-error");

  const searchSection = document.querySelector("#friend-search-section");
  const searchList = document.querySelector("#friend-search-results");
  const searchEmpty = document.querySelector("#friend-search-empty");

  const incomingList = document.querySelector("#incoming-list");
  const incomingEmpty = document.querySelector("#incoming-empty");
  const incomingBadge = document.querySelector("#incoming-count-badge");

  const outgoingWrapper = document.querySelector("#outgoing-wrapper");
  const outgoingList = document.querySelector("#outgoing-list");

  const friendsList = document.querySelector("#friends-list");
  const friendsEmpty = document.querySelector("#friends-empty");
  const friendsBadge = document.querySelector("#friends-count-badge");

  let searchTimer = null;
  let searchController = null;
  let lastQuery = typeof config.initialQuery === "string" ? config.initialQuery : "";
  let isActionBusy = false;

  function setActionButtonsDisabled(disabled) {
    for (const btn of root.querySelectorAll("button")) {
      btn.disabled = disabled;
    }
  }

  function showNotice(msg) {
    if (errorEl) errorEl.textContent = "";
    if (noticeEl) noticeEl.textContent = msg || "";
  }

  function showError(msg) {
    if (noticeEl) noticeEl.textContent = "";
    if (errorEl) errorEl.textContent = msg || "";
  }

  function createProfileIcon(muted = false) {
    const svg = document.createElementNS("http://www.w3.org/2000/svg", "svg");
    svg.setAttribute("class", `icon size-5 shrink-0 ${muted ? "text-muted" : "text-accent"}`);
    svg.setAttribute("aria-hidden", "true");
    const use = document.createElementNS("http://www.w3.org/2000/svg", "use");
    use.setAttribute("href", "#icon-profile");
    svg.append(use);
    return svg;
  }

  function createProfileLink(username, muted = false, small = false) {
    const clean = String(username || "");
    const link = document.createElement("a");
    link.href = `profile.php?u=${encodeURIComponent(clean)}`;
    link.className = "flex min-w-0 items-center gap-2.5 hover:text-accent";
    link.append(createProfileIcon(muted));

    const name = document.createElement("span");
    name.className = `${small ? "text-sm " : ""}font-semibold wrap-anywhere hover:underline`;
    name.textContent = clean;
    link.append(name);
    return link;
  }

  function renderSearchResults(results, query) {
    if (!searchSection || !searchList || !searchEmpty) return;
    const cleanQuery = (query || "").trim();
    if (cleanQuery.length < 2) {
      searchSection.hidden = true;
      searchEmpty.hidden = true;
      searchList.replaceChildren();
      return;
    }

    if (!Array.isArray(results) || results.length === 0) {
      searchSection.hidden = true;
      searchList.replaceChildren();
      searchEmpty.hidden = false;
      return;
    }

    searchEmpty.hidden = true;
    searchSection.hidden = false;
    searchList.replaceChildren();

    for (const item of results) {
      const li = document.createElement("li");
      li.className = "flex flex-wrap items-center justify-between gap-3 rounded-xl border border-line bg-raised/70 px-3.5 py-2.5";

      const left = createProfileLink(item.username, false, false);
      li.append(left);

      if (item.relation_status === "friends") {
        const badge = document.createElement("span");
        badge.className = "rounded-lg bg-selected px-3 py-1.5 text-xs font-semibold text-match";
        badge.textContent = tr("Znajomy", "Friend");
        li.append(badge);
      } else if (item.relation_status === "outgoing") {
        const badge = document.createElement("span");
        badge.className = "rounded-lg border border-line px-3 py-1.5 text-xs text-muted";
        badge.textContent = tr("Zaproszenie wysłane", "Invitation sent");
        li.append(badge);
      } else if (item.relation_status === "incoming") {
        const btn = document.createElement("button");
        btn.type = "button";
        btn.className = "action action-primary min-h-10 px-3.5 text-sm";
        btn.textContent = tr("Zaakceptuj", "Accept");
        btn.addEventListener("click", () => {
          performFriendAction({ action: "accept", friendship_id: item.friendship_id });
        });
        li.append(btn);
      } else {
        const btn = document.createElement("button");
        btn.type = "button";
        btn.className = "action action-primary min-h-10 px-3.5 text-sm";
        btn.textContent = tr("Dodaj do znajomych", "Add friend");
        btn.addEventListener("click", () => {
          performFriendAction({ action: "send_request", target_user_id: item.id });
        });
        li.append(btn);
      }

      searchList.append(li);
    }
  }

  function renderOverview(data) {
    const friends = Array.isArray(data.friends) ? data.friends : [];
    const incoming = Array.isArray(data.incoming) ? data.incoming : [];
    const outgoing = Array.isArray(data.outgoing) ? data.outgoing : [];

    // Zaproszenia przychodzące
    if (incomingBadge) {
      incomingBadge.textContent = String(incoming.length);
      incomingBadge.hidden = incoming.length === 0;
    }
    if (incomingList && incomingEmpty) {
      incomingList.replaceChildren();
      incomingList.hidden = incoming.length === 0;
      incomingEmpty.hidden = incoming.length > 0;

      for (const req of incoming) {
        const li = document.createElement("li");
        li.className = "flex flex-wrap items-center justify-between gap-3 rounded-xl border border-line bg-raised/70 p-3.5";

        const left = createProfileLink(req.username, false, false);

        const actions = document.createElement("div");
        actions.className = "flex items-center gap-2";

        const acceptBtn = document.createElement("button");
        acceptBtn.type = "button";
        acceptBtn.className = "action action-primary min-h-10 px-3.5 text-sm";
        acceptBtn.textContent = tr("Zaakceptuj", "Accept");
        acceptBtn.addEventListener("click", () => {
          performFriendAction({ action: "accept", friendship_id: req.friendship_id });
        });

        const declineBtn = document.createElement("button");
        declineBtn.type = "button";
        declineBtn.className = "action action-outline min-h-10 px-3.5 text-sm";
        declineBtn.textContent = tr("Odrzuć", "Decline");
        declineBtn.addEventListener("click", () => {
          performFriendAction({ action: "decline", friendship_id: req.friendship_id });
        });

        actions.append(acceptBtn, declineBtn);
        li.append(left, actions);
        incomingList.append(li);
      }
    }

    // Wysłane zaproszenia
    if (outgoingWrapper && outgoingList) {
      outgoingList.replaceChildren();
      outgoingWrapper.hidden = outgoing.length === 0;

      for (const out of outgoing) {
        const li = document.createElement("li");
        li.className = "flex flex-wrap items-center justify-between gap-3 rounded-xl border border-line/80 bg-page/50 px-3.5 py-2.5";

        const left = createProfileLink(out.username, true, true);

        const cancelBtn = document.createElement("button");
        cancelBtn.type = "button";
        cancelBtn.className = "action action-outline min-h-9 px-3 text-xs";
        cancelBtn.textContent = tr("Anuluj", "Cancel");
        cancelBtn.addEventListener("click", () => {
          performFriendAction({ action: "cancel", friendship_id: out.friendship_id });
        });

        li.append(left, cancelBtn);
        outgoingList.append(li);
      }
    }

    // Lista znajomych
    if (friendsBadge) {
      friendsBadge.textContent = String(friends.length);
    }
    if (friendsList && friendsEmpty) {
      friendsList.replaceChildren();
      friendsList.hidden = friends.length === 0;
      friendsEmpty.hidden = friends.length > 0;

      for (const friend of friends) {
        const li = document.createElement("li");
        li.className = "flex flex-wrap items-center justify-between gap-3 rounded-xl border border-line bg-raised/70 px-3.5 py-3";

        const left = createProfileLink(friend.username, false, false);

        const removeBtn = document.createElement("button");
        removeBtn.type = "button";
        removeBtn.className = "action action-outline min-h-10 px-3 text-sm text-error";
        removeBtn.textContent = tr("Usuń", "Remove");
        removeBtn.addEventListener("click", () => {
          if (!window.confirm(tr("Usunąć użytkownika :name ze znajomych?", "Remove :name from your friends?", { name: friend.username }))) return;
          performFriendAction({ action: "remove", friend_user_id: friend.user_id });
        });

        li.append(left, removeBtn);
        friendsList.append(li);
      }
    }

    if (Array.isArray(data.results)) {
      renderSearchResults(data.results, lastQuery);
    }
  }

  async function performFriendAction(fields) {
    if (isActionBusy) return false;
    isActionBusy = true;
    setActionButtonsDisabled(true);

    const formData = new FormData();
    formData.set("csrf_token", csrfToken);
    if (lastQuery.trim().length >= 2) {
      formData.set("q", lastQuery.trim());
    }
    for (const [k, v] of Object.entries(fields)) {
      if (v !== undefined && v !== null) {
        formData.set(k, String(v));
      }
    }

    try {
      const response = await fetch("api/friends.php", {
        method: "POST",
        body: formData,
        headers: {
          Accept: "application/json",
          "X-Requested-With": "XMLHttpRequest",
        },
      });
      const data = await response.json().catch(() => null);
      if (!response.ok || !data || data.ok !== true) {
        showError(data?.error || tr("Nie udało się wykonać akcji.", "Could not complete the action."));
        return false;
      }

      showNotice(data.message || tr("Zapisano zmiany.", "Changes saved."));
      renderOverview(data);
      return true;
    } catch {
      showError(tr("Błąd połączenia z serwerem. Spróbuj ponownie.", "Server connection error. Please try again."));
      return false;
    } finally {
      isActionBusy = false;
      setActionButtonsDisabled(false);
    }
  }

  async function runSearch(query) {
    const clean = query.trim();
    lastQuery = clean;

    if (clean.length < 2) {
      if (searchController) {
        searchController.abort();
        searchController = null;
      }
      renderSearchResults([], clean);
      return;
    }

    if (searchController) {
      searchController.abort();
    }
    const controller = new AbortController();
    searchController = controller;

    try {
      const url = `api/friends.php?q=${encodeURIComponent(clean)}`;
      const response = await fetch(url, {
        method: "GET",
        signal: controller.signal,
        headers: {
          Accept: "application/json",
          "X-Requested-With": "XMLHttpRequest",
        },
      });
      const data = await response.json().catch(() => null);
      if (clean !== lastQuery) return;
      if (!response.ok || !data || data.ok !== true) return;
      renderSearchResults(data.results || [], clean);
    } catch (err) {
      if (err && err.name === "AbortError") return;
    }
  }

  if (input) {
    input.addEventListener("input", () => {
      window.clearTimeout(searchTimer);
      searchTimer = window.setTimeout(() => runSearch(input.value), 240);
    });
  }

  if (addForm) {
    addForm.addEventListener("submit", async (event) => {
      event.preventDefault();
      if (isActionBusy) return;
      const identifier = (input?.value || "").trim();
      if (!identifier) {
        showError(tr("Podaj nazwę użytkownika lub login (e-mail).", "Enter a username or email address."));
        return;
      }
      window.clearTimeout(searchTimer);
      searchTimer = null;
      if (searchController) {
        searchController.abort();
        searchController = null;
      }
      const ok = await performFriendAction({ action: "send_request", identifier });
      if (ok && input) {
        input.value = "";
        lastQuery = "";
        renderSearchResults([], "");
      }
    });
  }

  // Inicjalizuj widoki z danych SSR, aby przyciski działały asynchronicznie bez przeładowania.
  renderOverview({
    friends: config.friends || [],
    incoming: config.incoming || [],
    outgoing: config.outgoing || [],
    results: Array.isArray(config.initialResults) && lastQuery.length >= 2 ? config.initialResults : null,
  });
})();
