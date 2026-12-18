(() => {
  const root = document.querySelector("#group-room-root");
  const configEl = document.querySelector("#group-room-config");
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

  const groupId = Number(config.groupId || 0);
  const csrfToken = typeof config.csrfToken === "string" ? config.csrfToken : "";
  if (!groupId) return;

  let currentState = config.initialState || null;
  let stateVersion = Number(currentState?.group?.state_version || 0);
  let pollTimer = null;
  let isBusy = false;
  let isActionBusy = false;
  let isPolling = false;
  let sessionExpired = false;

  const titleEl = document.querySelector("#group-room-title");
  const summaryEl = document.querySelector("#group-room-summary");
  const roleBadgeEl = document.querySelector("#group-role-badge");
  const syncIndicatorEl = document.querySelector("#group-sync-indicator");
  const managePendingBadge = document.querySelector("#manage-pending-badge");
  const noticeEl = document.querySelector("#group-room-notice");
  const errorEl = document.querySelector("#group-room-error");

  const movieCard = document.querySelector("#group-movie-card");
  const matchControls = document.querySelector("#group-match-controls");
  const matchWaiting = document.querySelector("#group-match-waiting");
  const movieEmpty = document.querySelector("#group-movie-empty");
  const movieEmptyTitle = document.querySelector("#group-movie-empty-title");
  const movieEmptyDesc = document.querySelector("#group-movie-empty-desc");
  const btnMatchStart = document.querySelector("#btn-group-match-start");
  const btnMatchReset = document.querySelector("#btn-group-match-reset");
  const btnMatchResetInline = document.querySelector("#btn-group-match-reset-inline");

  const moviesListEl = document.querySelector("#group-movies-list");
  const moviesSubtitleEl = document.querySelector("#group-movies-subtitle");
  const rejectedCounterEl = document.querySelector("#group-rejected-counter");

  const inviteCodeText = document.querySelector("#group-invite-code-text");
  const copyCodeBtn = document.querySelector("#copy-invite-code-btn");
  const copyLinkBtn = document.querySelector("#copy-invite-link-btn");
  const copyFeedback = document.querySelector("#copy-invite-feedback");

  const membersCountPill = document.querySelector("#members-count-pill");
  const membersList = document.querySelector("#group-members-list");

  const adminRequestsSection = document.querySelector("#group-admin-requests-section");
  const adminRequestsCount = document.querySelector("#admin-requests-count");
  const adminRequestsList = document.querySelector("#admin-requests-list");

  const adminInvitationsWrapper = document.querySelector("#admin-invitations-wrapper");
  const adminInvitationsList = document.querySelector("#admin-invitations-list");

  const invitableWrapper = document.querySelector("#invitable-friends-wrapper");
  const invitableList = document.querySelector("#invitable-friends-list");

  const myRequestsWrapper = document.querySelector("#my-requests-wrapper");
  const myRequestsList = document.querySelector("#my-requests-list");

  const memberAddForm = document.querySelector("#group-member-add-form");
  const memberIdentifierInput = document.querySelector("#group-member-identifier");

  const leaveBtn = document.querySelector("#open-leave-group-btn");
  const leaveDialog = document.querySelector("#leave-group-dialog");
  const cancelLeaveBtn = document.querySelector("#cancel-leave-group-dialog");

  function setNotice(msg) {
    if (errorEl) errorEl.textContent = "";
    if (noticeEl) noticeEl.textContent = msg || "";
  }

  function setError(msg) {
    if (noticeEl) noticeEl.textContent = "";
    if (errorEl) errorEl.textContent = msg || "";
  }

  function createIcon(id, cls = "icon size-5 shrink-0 text-accent") {
    const svg = document.createElementNS("http://www.w3.org/2000/svg", "svg");
    svg.setAttribute("class", cls);
    svg.setAttribute("aria-hidden", "true");
    const use = document.createElementNS("http://www.w3.org/2000/svg", "use");
    use.setAttribute("href", `#${id}`);
    svg.append(use);
    return svg;
  }

  async function copyToClipboard(text, successMsg) {
    if (!text) return;
    try {
      if (navigator.clipboard && typeof navigator.clipboard.writeText === "function") {
        await navigator.clipboard.writeText(text);
      } else {
        const tmp = document.createElement("textarea");
        tmp.value = text;
        tmp.style.position = "fixed";
        tmp.style.opacity = "0";
        document.body.append(tmp);
        tmp.select();
        document.execCommand("copy");
        tmp.remove();
      }
      if (copyFeedback) copyFeedback.textContent = successMsg;
    } catch {
      if (copyFeedback) {
        copyFeedback.textContent = tr(
          "Nie udało się skopiować automatycznie — skopiuj ręcznie.",
          "Could not copy automatically — please copy manually.",
        );
      }
    }
  }

  if (copyCodeBtn) {
    copyCodeBtn.addEventListener("click", () => {
      copyToClipboard(
        copyCodeBtn.dataset.copyValue || "",
        tr("Skopiowano kod lobby do schowka.", "Lobby code copied to clipboard."),
      );
    });
  }

  if (copyLinkBtn) {
    copyLinkBtn.addEventListener("click", () => {
      copyToClipboard(
        copyLinkBtn.dataset.copyValue || "",
        tr("Skopiowano link zaproszeniowy do schowka.", "Invite link copied to clipboard."),
      );
    });
  }

  if (leaveBtn && leaveDialog) {
    leaveBtn.addEventListener("click", () => {
      if (!leaveDialog.open) leaveDialog.showModal();
    });
    if (cancelLeaveBtn) {
      cancelLeaveBtn.addEventListener("click", () => leaveDialog.close());
    }
    leaveDialog.addEventListener("click", (event) => {
      if (event.target !== leaveDialog) return;
      const rect = leaveDialog.getBoundingClientRect();
      if (
        event.clientX < rect.left ||
        event.clientX > rect.right ||
        event.clientY < rect.top ||
        event.clientY > rect.bottom
      ) {
        leaveDialog.close();
      }
    });
  }

  function renderMovie(state) {
    const movies = Array.isArray(state.current_movies) && state.current_movies.length > 0
      ? state.current_movies
      : (state.current_movie ? [state.current_movie] : []);
    const rejectedCount = Number(state.group?.rejected_count || 0);

    if (movies.length === 0) {
      if (movieCard) movieCard.hidden = true;
      if (movieEmpty) movieEmpty.hidden = false;

      if (rejectedCount > 0) {
        if (movieEmptyTitle) {
          movieEmptyTitle.textContent = tr(
            "Wszystkie propozycje zostały sprawdzone",
            "All recommendations have been reviewed",
          );
        }
        if (movieEmptyDesc) {
          movieEmptyDesc.textContent = tr(
            "Zresetuj listę odrzuconych filmów w tej grupie, aby ponownie dobrać listę 5 wspólnych tytułów.",
            "Reset the dismissed movies list in this group to generate a fresh list of 5 shared picks.",
          );
        }
        if (btnMatchStart) btnMatchStart.hidden = true;
        if (btnMatchReset) btnMatchReset.hidden = false;
      } else {
        if (movieEmptyTitle) {
          movieEmptyTitle.textContent = tr("Gotowi na wspólny seans?", "Ready for a movie night?");
        }
        if (movieEmptyDesc) {
          movieEmptyDesc.textContent = tr(
            "Algorytm połączy preferencje wszystkich uczestników pokoju i zaproponuje listę 5 najlepiej dopasowanych filmów.",
            "The algorithm will combine everyone's preferences in the room and suggest the top 5 best-matching movies.",
          );
        }
        if (btnMatchStart) btnMatchStart.hidden = false;
        if (btnMatchReset) btnMatchReset.hidden = true;
      }
      return;
    }

    if (movieEmpty) movieEmpty.hidden = true;
    if (movieCard) movieCard.hidden = false;

    const pickedBy = state.picked_by || movies[0]?.picked_by || "";
    if (moviesSubtitleEl) {
      const base = tr("Top :count propozycji dla grupy", "Top :count picks for the group", {
        count: movies.length,
      });
      moviesSubtitleEl.textContent = pickedBy
        ? tr(":base · Dobrał(a): :user", ":base · Picked by: :user", { base, user: pickedBy })
        : base;
    }

    if (rejectedCounterEl) {
      rejectedCounterEl.textContent = tr("Odrzucone: :count", "Dismissed: :count", { count: rejectedCount });
      rejectedCounterEl.hidden = rejectedCount <= 0;
    }

    if (btnMatchResetInline) {
      btnMatchResetInline.hidden = rejectedCount <= 0;
    }

    if (!moviesListEl) return;
    moviesListEl.replaceChildren();

    movies.forEach((movie, idx) => {
      const rankNum = Number(movie.rank || idx + 1);
      const detailsHref = movie.details_url || `movie.php?id=${encodeURIComponent(String(movie.id))}`;

      const li = document.createElement("li");
      li.className = "flex flex-col gap-3 rounded-xl border border-line bg-raised/70 p-3 sm:flex-row sm:items-center sm:gap-4";

      const mainWrap = document.createElement("div");
      mainWrap.className = "flex min-w-0 flex-1 items-start gap-3";

      const posterLink = document.createElement("a");
      posterLink.href = detailsHref;
      posterLink.tabIndex = -1;
      posterLink.setAttribute("aria-hidden", "true");
      posterLink.className = "relative grid aspect-[2/3] w-16 shrink-0 place-items-center overflow-hidden rounded-lg bg-page sm:w-20";

      const fallback = document.createElement("span");
      fallback.className = "px-1 text-center text-[0.65rem] text-muted";
      fallback.textContent = tr("Brak plakatu", "No poster");

      const img = document.createElement("img");
      img.alt = "";
      img.width = 80;
      img.height = 120;
      img.loading = "lazy";
      img.decoding = "async";
      img.className = "movie-poster";
      if (typeof showMoviePoster === "function") {
        showMoviePoster(img, fallback, movie.poster || null);
      } else if (movie.poster) {
        img.src = movie.poster;
        img.hidden = false;
        fallback.hidden = true;
      } else {
        img.hidden = true;
        fallback.hidden = false;
      }

      const rankBadge = document.createElement("span");
      rankBadge.className = "absolute top-1 left-1 rounded-md bg-page/85 px-1.5 py-0.5 text-[0.6875rem] font-bold text-focus";
      rankBadge.textContent = `#${rankNum}`;

      posterLink.append(fallback, img, rankBadge);

      const info = document.createElement("div");
      info.className = "min-w-0 flex-1";

      if (movie.match) {
        const matchP = document.createElement("p");
        matchP.className = "text-xs font-semibold text-match sm:text-sm";
        matchP.textContent = String(movie.match);
        info.append(matchP);
      }

      const h3 = document.createElement("h3");
      h3.className = "mt-0.5 text-base font-bold leading-snug wrap-anywhere sm:text-lg";
      const titleLink = document.createElement("a");
      titleLink.href = detailsHref;
      titleLink.className = "hover:underline";
      titleLink.textContent = String(movie.title || "");
      h3.append(titleLink);
      info.append(h3);

      if (movie.meta) {
        const metaP = document.createElement("p");
        metaP.className = "mt-0.5 text-xs text-muted sm:text-sm";
        metaP.textContent = String(movie.meta);
        info.append(metaP);
      }

      if (movie.reason) {
        const reasonP = document.createElement("p");
        reasonP.className = "mt-1 text-xs text-muted/85";
        reasonP.textContent = String(movie.reason);
        info.append(reasonP);
      }

      mainWrap.append(posterLink, info);

      const actions = document.createElement("div");
      actions.className = "flex shrink-0 items-center gap-2 sm:flex-col sm:items-stretch";

      const detailsBtn = document.createElement("a");
      detailsBtn.href = detailsHref;
      detailsBtn.className = "action action-outline min-h-9 flex-1 px-3 text-xs sm:flex-none";
      detailsBtn.textContent = tr("Szczegóły", "Details");

      const dismissBtn = document.createElement("button");
      dismissBtn.type = "button";
      dismissBtn.className = "action min-h-9 flex-1 border border-line bg-page/60 px-2.5 text-xs text-muted hover:border-error/70 hover:text-error sm:flex-none";
      dismissBtn.title = tr("Odrzuć ten film i dobierz inny", "Dismiss this movie and pick another");
      dismissBtn.dataset.groupMatchAction = "dismiss_one";
      dismissBtn.append(createIcon("icon-close", "icon size-3.5"), tr("Odrzuć", "Dismiss"));
      dismissBtn.addEventListener("click", () => {
        postGroupMatch("dismiss_one", movie.id);
      });

      actions.append(detailsBtn, dismissBtn);
      li.append(mainWrap, actions);
      moviesListEl.append(li);
    });
  }

  function renderMembers(state) {
    const members = Array.isArray(state.members) ? state.members : [];
    const isAdmin = Boolean(state.group?.is_admin);

    if (membersCountPill) {
      membersCountPill.textContent = String(state.group?.member_count_label || `${members.length}`);
    }
    if (!membersList) return;
    membersList.replaceChildren();

    for (const member of members) {
      const li = document.createElement("li");
      li.className = "flex flex-wrap items-center justify-between gap-2 rounded-xl border border-line bg-raised/70 px-3 py-2.5";

      const left = document.createElement("div");
      left.className = "flex min-w-0 items-center gap-2";
      left.append(createIcon("icon-profile"));

      const name = document.createElement("span");
      name.className = "font-semibold wrap-anywhere";
      name.textContent = member.is_me
        ? tr(":name (Ty)", ":name (You)", { name: member.username })
        : String(member.username || "");
      left.append(name);

      const right = document.createElement("div");
      right.className = "flex items-center gap-2";

      if (member.is_admin) {
        const badge = document.createElement("span");
        badge.className = "rounded-lg bg-selected px-2 py-0.5 text-xs font-semibold text-focus";
        badge.textContent = tr("Administrator", "Admin");
        right.append(badge);
      } else if (isAdmin) {
        const removeBtn = document.createElement("button");
        removeBtn.type = "button";
        removeBtn.className = "action action-outline min-h-9 px-2.5 text-xs text-error";
        removeBtn.textContent = tr("Usuń", "Remove");
        removeBtn.addEventListener("click", () => {
          if (!window.confirm(tr("Usunąć użytkownika :name z grupy?", "Remove :name from the group?", { name: member.username }))) return;
          postGroupAction({
            action: "remove_member",
            group_id: groupId,
            target_user_id: member.id,
          });
        });
        right.append(removeBtn);
      }

      li.append(left, right);
      membersList.append(li);
    }
  }

  function renderRequestsAndFriends(state) {
    const isAdmin = Boolean(state.group?.is_admin);
    const pending = Array.isArray(state.pending_requests) ? state.pending_requests : [];
    const myReqs = Array.isArray(state.my_requests) ? state.my_requests : [];
    const friends = Array.isArray(state.invitable_friends) ? state.invitable_friends : [];

    // Badge na przycisku "Zarządzaj grupą"
    if (managePendingBadge) {
      managePendingBadge.textContent = String(pending.length);
      managePendingBadge.hidden = !isAdmin || pending.length === 0;
    }

    // Sekcja próśb dla administratora
    if (adminRequestsSection && adminRequestsList && adminRequestsCount) {
      adminRequestsCount.textContent = String(pending.length);
      adminRequestsSection.hidden = !isAdmin || pending.length === 0;
      adminRequestsList.replaceChildren();

      for (const req of pending) {
        const li = document.createElement("li");
        li.className = "rounded-xl border border-line bg-raised/70 p-3";

        const p = document.createElement("p");
        p.className = "text-sm wrap-anywhere";
        const requesterStrong = document.createElement("strong");
        requesterStrong.className = "text-ink";
        requesterStrong.textContent = String(req.requester_username || "");
        const targetStrong = document.createElement("strong");
        targetStrong.className = "text-focus";
        targetStrong.textContent = String(req.target_username || "");
        p.append(requesterStrong, tr(" prosi o dodanie: ", " requests to add: "), targetStrong);

        const btnRow = document.createElement("div");
        btnRow.className = "mt-2.5 flex flex-wrap gap-2";

        const approveBtn = document.createElement("button");
        approveBtn.type = "button";
        approveBtn.className = "action action-primary min-h-9 px-3 text-xs";
        approveBtn.textContent = tr("Zaakceptuj i wyślij zaproszenie", "Approve & send invite");
        approveBtn.addEventListener("click", () => {
          postGroupAction({
            action: "review_member_request",
            group_id: groupId,
            request_id: req.id,
            decision: "approve",
          });
        });

        const rejectBtn = document.createElement("button");
        rejectBtn.type = "button";
        rejectBtn.className = "action action-outline min-h-9 px-3 text-xs";
        rejectBtn.textContent = tr("Odrzuć", "Decline");
        rejectBtn.addEventListener("click", () => {
          postGroupAction({
            action: "review_member_request",
            group_id: groupId,
            request_id: req.id,
            decision: "reject",
          });
        });

        btnRow.append(approveBtn, rejectBtn);
        li.append(p, btnRow);
        adminRequestsList.append(li);
      }
    }

    // Znajomi do szybkiego dodania / wysłania prośby
    if (invitableWrapper && invitableList) {
      invitableWrapper.hidden = friends.length === 0;
      invitableList.replaceChildren();

      for (const friend of friends) {
        const li = document.createElement("li");
        const btn = document.createElement("button");
        btn.type = "button";
        btn.className = "inline-flex min-h-9 items-center gap-1.5 rounded-xl border border-line bg-raised px-3 py-1.5 text-xs font-semibold text-ink hover:border-accent hover:bg-selected";
        btn.append(createIcon("icon-plus", "icon size-3.5 text-accent"), String(friend.username || ""));
        btn.addEventListener("click", () => {
          postGroupAction({
            action: isAdmin ? "invite_member" : "request_add_member",
            group_id: groupId,
            target_user_id: friend.id,
          });
        });
        li.append(btn);
        invitableList.append(li);
      }
    }

    // Wysłane zaproszenia oczekujące na potwierdzenie (dla administratora)
    const pendingInvites = Array.isArray(state.pending_invitations) ? state.pending_invitations : [];
    if (adminInvitationsWrapper && adminInvitationsList) {
      adminInvitationsWrapper.hidden = !isAdmin || pendingInvites.length === 0;
      adminInvitationsList.replaceChildren();

      for (const inv of pendingInvites) {
        const li = document.createElement("li");
        li.className = "flex flex-wrap items-center justify-between gap-2 rounded-xl border border-line/80 bg-page/50 px-3 py-2 text-xs";

        const name = document.createElement("span");
        name.className = "font-semibold text-ink wrap-anywhere";
        name.textContent = String(inv.invited_username || "");

        const right = document.createElement("div");
        right.className = "flex items-center gap-2";

        const status = document.createElement("span");
        status.className = "text-accent";
        status.textContent = tr("Oczekuje na potwierdzenie", "Pending confirmation");

        const cancelBtn = document.createElement("button");
        cancelBtn.type = "button";
        cancelBtn.className = "rounded-lg border border-line px-2 py-1 text-muted hover:text-ink";
        cancelBtn.textContent = tr("Anuluj", "Cancel");
        cancelBtn.addEventListener("click", () => {
          postGroupAction({
            action: "cancel_group_invite",
            group_id: groupId,
            invitation_id: inv.id,
          });
        });

        right.append(status, cancelBtn);
        li.append(name, right);
        adminInvitationsList.append(li);
      }
    }

    // Własne prośby zwykłego członka
    if (myRequestsWrapper && myRequestsList) {
      myRequestsWrapper.hidden = isAdmin || myReqs.length === 0;
      myRequestsList.replaceChildren();

      for (const req of myReqs) {
        const li = document.createElement("li");
        li.className = "flex flex-wrap items-center justify-between gap-2 rounded-xl border border-line/80 bg-page/50 px-3 py-2 text-xs";

        const name = document.createElement("span");
        name.className = "font-semibold text-ink wrap-anywhere";
        name.textContent = String(req.target_username || "");

        const right = document.createElement("div");
        right.className = "flex items-center gap-2";

        if (req.status === "pending") {
          const status = document.createElement("span");
          status.className = "text-accent";
          status.textContent = tr("Oczekuje na akceptację", "Pending approval");

          const cancelBtn = document.createElement("button");
          cancelBtn.type = "button";
          cancelBtn.className = "rounded-lg border border-line px-2 py-1 text-muted hover:text-ink";
          cancelBtn.textContent = tr("Anuluj", "Cancel");
          cancelBtn.addEventListener("click", () => {
            postGroupAction({
              action: "cancel_member_request",
              group_id: groupId,
              request_id: req.id,
            });
          });
          right.append(status, cancelBtn);
        } else if (req.status === "approved") {
          const status = document.createElement("span");
          status.className = "text-match";
          status.textContent = tr("Zaakceptowana", "Approved");
          right.append(status);
        } else {
          const status = document.createElement("span");
          status.className = "text-error";
          status.textContent = tr("Odrzucona", "Declined");
          right.append(status);
        }

        li.append(name, right);
        myRequestsList.append(li);
      }
    }
  }

  function applyState(state) {
    if (!state || !state.group) return;

    const incomingVersion = Number(state.group.state_version);
    if (Number.isFinite(incomingVersion) && incomingVersion < stateVersion) {
      return;
    }

    // Jeśli zmieniła się rola użytkownika (np. przekazano administratora), przeładuj stronę aby odświeżyć układ przycisków.
    if (currentState && currentState.group && Boolean(currentState.group.is_admin) !== Boolean(state.group.is_admin)) {
      window.location.reload();
      return;
    }

    currentState = state;
    stateVersion = Number.isFinite(incomingVersion) ? incomingVersion : stateVersion;

    if (titleEl) titleEl.textContent = String(state.group.name || "");
    if (summaryEl) summaryEl.textContent = String(state.group.summary || "");
    if (roleBadgeEl) roleBadgeEl.textContent = state.group.is_admin ? tr("Administrator", "Admin") : tr("Członek", "Member");

    if (inviteCodeText) inviteCodeText.textContent = String(state.group.invite_code || "");
    if (copyCodeBtn) copyCodeBtn.dataset.copyValue = String(state.group.invite_code || "");
    if (copyLinkBtn) copyLinkBtn.dataset.copyValue = String(state.group.invite_url || "");

    renderMovie(state);
    renderMembers(state);
    renderRequestsAndFriends(state);

    syncMatchControls();
    if (isActionBusy) {
      setGroupActionControlsDisabled(true);
    }
  }

  function updateSummaryExpiryLabel(expiryLabel) {
    if (typeof expiryLabel !== "string" || !expiryLabel) return;
    if (currentState && currentState.group) {
      currentState.group.expiry_label = expiryLabel;
      const parts = [
        currentState.group.is_temporary ? "Lobby tymczasowe" : "Grupa stała",
        String(currentState.group.member_count_label || ""),
      ].filter(Boolean);
      if (currentState.group.is_temporary) {
        parts.push(expiryLabel);
      }
      const updatedSummary = parts.join(" · ");
      currentState.group.summary = updatedSummary;
      if (summaryEl) {
        summaryEl.textContent = updatedSummary;
      }
    } else if (summaryEl) {
      const currentText = (summaryEl.textContent || "").trim();
      const parts = currentText.split(" · ");
      if (parts.length >= 3) {
        parts[parts.length - 1] = expiryLabel;
        summaryEl.textContent = parts.join(" · ");
      }
    }
  }

  function handleSessionExpired(loginUrl) {
    if (sessionExpired) return;
    sessionExpired = true;
    syncMatchControls();
    stopPolling();

    const targetUrl =
      typeof loginUrl === "string" &&
      loginUrl.startsWith("login.php") &&
      !loginUrl.includes("://")
        ? loginUrl
        : `login.php?next=${encodeURIComponent(`group.php?id=${groupId}`)}`;

    if (syncIndicatorEl) {
      syncIndicatorEl.replaceChildren();
      const dot = document.createElement("span");
      dot.className = "size-2 rounded-full bg-error";
      dot.setAttribute("aria-hidden", "true");

      const label = document.createElement("span");
      label.className = "text-error";
      label.textContent = "Sesja wygasła · ";

      const link = document.createElement("a");
      link.href = targetUrl;
      link.className = "font-semibold text-accent underline hover:text-ink";
      link.textContent = "Zaloguj się ponownie";

      syncIndicatorEl.append(dot, label, link);
    }

    setError("Twoja sesja wygasła. Zaloguj się ponownie, aby wznowić synchronizację pokoju.");
  }

  function syncMatchControls() {
    const waiting = (currentState?.members?.length ?? 0) < 2;
    if (matchWaiting) matchWaiting.hidden = !waiting;
    if (matchControls) matchControls.disabled = waiting || isBusy || sessionExpired;
  }

  function setGroupActionControlsDisabled(disabled) {
    const selectors = [
      "#group-members-list button",
      "#admin-requests-list button",
      "#invitable-friends-list button",
      "#admin-invitations-list button",
      "#my-requests-list button",
      "#group-member-add-form button[type='submit']",
    ];
    for (const btn of root.querySelectorAll(selectors.join(", "))) {
      btn.disabled = disabled;
    }
  }

  async function postGroupMatch(mode, movieId = null) {
    if (isBusy || sessionExpired || matchControls?.disabled) return;
    isBusy = true;
    syncMatchControls();

    const formData = new FormData();
    formData.set("csrf_token", csrfToken);
    formData.set("group_id", String(groupId));
    formData.set("mode", mode);
    if (movieId !== null && movieId !== undefined) {
      formData.set("movie_id", String(movieId));
    }

    try {
      const response = await fetch("api/group_match.php", {
        method: "POST",
        body: formData,
        headers: {
          Accept: "application/json",
          "X-Requested-With": "XMLHttpRequest",
        },
      });
      const data = await response.json().catch(() => null);
      if (response.status === 401) {
        handleSessionExpired(data?.login_url);
        return;
      }
      if (!response.ok || !data || data.ok !== true) {
        setError(data?.error || tr("Nie udało się dobrać filmów.", "Could not match movies."));
        return;
      }
      setNotice(data.message || tr("Zaktualizowano listę propozycji.", "Recommendations updated."));
      if (data.state) {
        applyState(data.state);
      }
    } catch {
      setError(tr("Błąd połączenia podczas dobierania filmów.", "Connection error while matching movies."));
    } finally {
      isBusy = false;
      syncMatchControls();
    }
  }

  async function postGroupAction(fields) {
    if (isActionBusy || sessionExpired) return false;
    isActionBusy = true;
    setGroupActionControlsDisabled(true);

    const formData = new FormData();
    formData.set("csrf_token", csrfToken);
    for (const [k, v] of Object.entries(fields)) {
      if (v !== undefined && v !== null) {
        formData.set(k, String(v));
      }
    }

    try {
      const response = await fetch("api/group_actions.php", {
        method: "POST",
        body: formData,
        headers: {
          Accept: "application/json",
          "X-Requested-With": "XMLHttpRequest",
        },
      });
      const data = await response.json().catch(() => null);
      if (response.status === 401) {
        handleSessionExpired(data?.login_url);
        return false;
      }
      if (!response.ok || !data || data.ok !== true) {
        setError(data?.error || tr("Nie udało się wykonać akcji.", "Could not complete the action."));
        return false;
      }
      setNotice(data.message || tr("Zapisano zmiany.", "Changes saved."));
      if (data.state) {
        applyState(data.state);
      }
      return true;
    } catch {
      setError(tr("Błąd połączenia z serwerem. Spróbuj ponownie.", "Server connection error. Please try again."));
      return false;
    } finally {
      isActionBusy = false;
      setGroupActionControlsDisabled(false);
    }
  }

  for (const form of root.querySelectorAll("[data-group-match-form]")) {
    form.addEventListener("submit", (event) => {
      event.preventDefault();
      const mode = form.getAttribute("data-group-match-form");
      if (!mode) return;
      postGroupMatch(mode);
    });
  }

  if (memberAddForm) {
    memberAddForm.addEventListener("submit", async (event) => {
      event.preventDefault();
      const identifier = (memberIdentifierInput?.value || "").trim();
      if (!identifier) {
        setError(tr("Podaj nazwę użytkownika lub login (e-mail).", "Enter a username or email address."));
        return;
      }
      const action = currentState?.group?.is_admin ? "invite_member" : "request_add_member";
      const ok = await postGroupAction({ action, group_id: groupId, identifier });
      if (ok && memberIdentifierInput) {
        memberIdentifierInput.value = "";
      }
    });
  }

  // Polling stanu pokoju co 2,5 sekundy (synchronizacja na żywo dla wszystkich uczestników)
  async function pollGroupState() {
    if (document.hidden || isPolling || sessionExpired) return;
    isPolling = true;
    try {
      const url = `api/group_state.php?id=${encodeURIComponent(String(groupId))}&since_version=${encodeURIComponent(String(stateVersion))}`;
      const response = await fetch(url, {
        method: "GET",
        headers: {
          Accept: "application/json",
          "X-Requested-With": "XMLHttpRequest",
        },
      });

      const data = await response.json().catch(() => null);
      if (response.status === 401) {
        handleSessionExpired(data?.login_url);
        return;
      }
      if (response.status === 404 || data?.removed) {
        stopPolling();
        window.location.href = data?.redirect || "groups.php";
        return;
      }
      if (!response.ok || !data || data.ok !== true) return;

      if (data.unchanged === true && typeof data.expiry_label === "string") {
        updateSummaryExpiryLabel(data.expiry_label);
        return;
      }

      if (data.unchanged === false && data.state) {
        if (!isBusy && !isActionBusy) {
          applyState(data.state);
        }
      }
    } catch {
      // Cichy retry przy kolejnym cyklu pollingu
    } finally {
      isPolling = false;
    }
  }

  function startPolling() {
    if (pollTimer !== null || sessionExpired) return;
    pollTimer = window.setInterval(pollGroupState, 2500);
  }

  function stopPolling() {
    if (pollTimer !== null) {
      window.clearInterval(pollTimer);
      pollTimer = null;
    }
  }

  document.addEventListener("visibilitychange", () => {
    if (document.hidden) {
      stopPolling();
    } else if (!sessionExpired) {
      pollGroupState();
      startPolling();
    }
  });

  if (currentState) {
    applyState(currentState);
  }
  startPolling();
})();
