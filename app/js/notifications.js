(() => {
  const trigger = document.querySelector("[data-notif-trigger]");
  const popover = document.querySelector("[data-notif-popover]");
  const listEl = document.querySelector("[data-notif-list]");
  const emptyEl = document.querySelector("[data-notif-empty]");
  const statusEl = document.querySelector("[data-notif-status]");
  const configEl = document.querySelector("#app-notifications-config");

  if (!trigger || !popover || !listEl || !configEl) return;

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
  let pollTimer = null;
  let busy = false;
  let isRefreshing = false;
  let refreshSeq = 0;
  let sessionExpired = false;

  function formatBadge(count) {
    return count > 9 ? "9+" : String(count);
  }

  function updateBadges(data) {
    const total = Number(data?.total_count || 0);
    const friendsCount = Number(data?.friend_requests_count || 0);
    const groupsCount = Number(data?.group_invitations_count || 0) + Number(data?.group_member_requests_count || 0);

    for (const el of document.querySelectorAll("[data-notif-badge]")) {
      el.textContent = formatBadge(total);
      el.hidden = total <= 0;
    }

    for (const el of document.querySelectorAll("[data-nav-friends-badge]")) {
      el.textContent = formatBadge(friendsCount);
      el.hidden = friendsCount <= 0;
    }

    for (const el of document.querySelectorAll("[data-nav-groups-badge]")) {
      el.textContent = formatBadge(groupsCount);
      el.hidden = groupsCount <= 0;
    }

    trigger.setAttribute(
      "aria-label",
      total > 0
        ? tr("Powiadomienia (:count nowe)", "Notifications (:count new)", { count: total })
        : tr("Powiadomienia", "Notifications"),
    );
  }

  function setStatus(message, isError = false) {
    if (!statusEl) return;
    statusEl.textContent = message || "";
    statusEl.classList.toggle("text-error", isError);
    statusEl.classList.toggle("text-match", !isError && Boolean(message));
  }

  function setActionButtonsDisabled(disabled) {
    for (const btn of listEl.querySelectorAll("button")) {
      btn.disabled = disabled;
    }
  }

  async function runNotificationAction(url, fields, successFallback, options = {}) {
    if (busy || sessionExpired) return;
    const followRedirect = Boolean(options && options.followRedirect);
    busy = true;
    setActionButtonsDisabled(true);
    setStatus("");

    const formData = new FormData();
    formData.set("csrf_token", csrfToken);
    for (const [key, value] of Object.entries(fields)) {
      if (value !== undefined && value !== null) {
        formData.set(key, String(value));
      }
    }

    try {
      const response = await fetch(url, {
        method: "POST",
        body: formData,
        headers: {
          Accept: "application/json",
          "X-Requested-With": "XMLHttpRequest",
        },
      });
      const data = await response.json().catch(() => null);
      if (response.status === 401) {
        sessionExpired = true;
        stopPolling();
        setStatus(data?.error || "Sesja wygasła. Zaloguj się ponownie.", true);
        return;
      }
      if (!response.ok || !data || data.ok !== true) {
        setStatus(data?.error || tr("Nie udało się wykonać akcji.", "Could not complete the action."), true);
        return;
      }

      setStatus(data.message || successFallback || tr("Zapisano.", "Saved."));
      if (followRedirect && typeof data.redirect === "string" && data.redirect.startsWith("group.php?id=")) {
        window.location.href = data.redirect;
        return;
      }
      await refreshNotifications(true);
    } catch {
      setStatus(tr("Błąd połączenia. Spróbuj ponownie.", "Connection error. Please try again."), true);
    } finally {
      busy = false;
      setActionButtonsDisabled(false);
    }
  }

  function renderItems(data) {
    const items = Array.isArray(data?.items) ? data.items : [];
    updateBadges(data);
    listEl.replaceChildren();

    if (emptyEl) {
      emptyEl.hidden = items.length > 0;
    }
    listEl.hidden = items.length === 0;

    for (const item of items) {
      const li = document.createElement("li");
      li.className = "rounded-xl border border-line bg-raised/70 p-3";

      const title = document.createElement("p");
      title.className = "text-xs font-semibold text-accent";
      title.textContent = String(item.title || tr("Powiadomienie", "Notification"));

      const desc = document.createElement("p");
      desc.className = "mt-0.5 text-sm leading-5 text-ink wrap-anywhere";
      desc.textContent = String(item.description || "");

      const actions = document.createElement("div");
      actions.className = "mt-2.5 flex flex-wrap gap-2";

      if (item.type === "friend_request" && item.friendship_id) {
        const acceptBtn = document.createElement("button");
        acceptBtn.type = "button";
        acceptBtn.className = "action action-primary min-h-9 px-3 text-xs";
        acceptBtn.textContent = tr("Akceptuj", "Accept");
        acceptBtn.addEventListener("click", () => {
          runNotificationAction(
            "api/friends.php",
            { action: "accept", friendship_id: item.friendship_id },
            tr("Zaakceptowano zaproszenie do znajomych.", "Friend request accepted."),
          );
        });

        const declineBtn = document.createElement("button");
        declineBtn.type = "button";
        declineBtn.className = "action action-outline min-h-9 px-3 text-xs";
        declineBtn.textContent = tr("Odrzuć", "Decline");
        declineBtn.addEventListener("click", () => {
          runNotificationAction(
            "api/friends.php",
            { action: "decline", friendship_id: item.friendship_id },
            tr("Odrzucono zaproszenie do znajomych.", "Friend request declined."),
          );
        });

        actions.append(acceptBtn, declineBtn);
      } else if (item.type === "group_invitation" && item.invitation_id) {
        const acceptBtn = document.createElement("button");
        acceptBtn.type = "button";
        acceptBtn.className = "action action-primary min-h-9 px-3 text-xs";
        acceptBtn.textContent = tr("Dołącz", "Join");
        acceptBtn.addEventListener("click", () => {
          runNotificationAction(
            "api/group_actions.php",
            { action: "respond_group_invite", invitation_id: item.invitation_id, decision: "accept" },
            tr("Dołączono do grupy.", "Joined the group."),
            { followRedirect: true },
          );
        });

        const declineBtn = document.createElement("button");
        declineBtn.type = "button";
        declineBtn.className = "action action-outline min-h-9 px-3 text-xs";
        declineBtn.textContent = tr("Odrzuć", "Decline");
        declineBtn.addEventListener("click", () => {
          runNotificationAction(
            "api/group_actions.php",
            { action: "respond_group_invite", invitation_id: item.invitation_id, decision: "decline" },
            tr("Odrzucono zaproszenie do grupy.", "Group invitation declined."),
          );
        });

        actions.append(acceptBtn, declineBtn);
      } else if (item.type === "group_member_request" && item.request_id && item.group_id) {
        const approveBtn = document.createElement("button");
        approveBtn.type = "button";
        approveBtn.className = "action action-primary min-h-9 px-3 text-xs";
        approveBtn.textContent = tr("Zaproś", "Invite");
        approveBtn.addEventListener("click", () => {
          runNotificationAction(
            "api/group_actions.php",
            {
              action: "review_member_request",
              group_id: item.group_id,
              request_id: item.request_id,
              decision: "approve",
            },
            tr("Zaakceptowano prośbę i wysłano zaproszenie.", "Request approved and invitation sent."),
          );
        });

        const rejectBtn = document.createElement("button");
        rejectBtn.type = "button";
        rejectBtn.className = "action action-outline min-h-9 px-3 text-xs";
        rejectBtn.textContent = "Odrzuć";
        rejectBtn.addEventListener("click", () => {
          runNotificationAction(
            "api/group_actions.php",
            {
              action: "review_member_request",
              group_id: item.group_id,
              request_id: item.request_id,
              decision: "reject",
            },
            "Odrzucono prośbę o dodanie."
          );
        });

        const openLink = document.createElement("a");
        openLink.href = typeof item.href === "string" ? item.href : `group.php?id=${encodeURIComponent(String(item.group_id))}`;
        openLink.className = "action action-outline min-h-9 px-3 text-xs";
        openLink.textContent = tr("Otwórz grupę", "Open group");

        actions.append(approveBtn, rejectBtn, openLink);
      } else if (item.href) {
        const link = document.createElement("a");
        link.href = String(item.href);
        link.className = "action action-outline min-h-9 px-3 text-xs";
        link.textContent = tr("Zobacz", "View");
        actions.append(link);
      }

      li.append(title, desc, actions);
      listEl.append(li);
    }
  }

  async function refreshNotifications(force = false) {
    if (document.hidden || sessionExpired) return;
    if (!force && isRefreshing) return;
    const seq = ++refreshSeq;
    isRefreshing = true;
    try {
      const response = await fetch("api/notifications.php", {
        method: "GET",
        headers: {
          Accept: "application/json",
          "X-Requested-With": "XMLHttpRequest",
        },
      });
      if (seq !== refreshSeq) return;
      if (response.status === 401) {
        sessionExpired = true;
        stopPolling();
        return;
      }
      if (!response.ok) return;
      const data = await response.json().catch(() => null);
      if (seq !== refreshSeq) return;
      if (data && data.ok === true) {
        renderItems(data);
      }
    } catch {
      // Cichy retry przy kolejnym cyklu
    } finally {
      if (seq === refreshSeq) {
        isRefreshing = false;
      }
    }
  }

  function startPolling() {
    if (pollTimer !== null || sessionExpired) return;
    pollTimer = window.setInterval(refreshNotifications, 15000);
  }

  function stopPolling() {
    if (pollTimer !== null) {
      window.clearInterval(pollTimer);
      pollTimer = null;
    }
  }

  popover.addEventListener("toggle", (event) => {
    if (event.newState === "open") {
      if (sessionExpired) {
        setStatus("Sesja wygasła. Odśwież stronę, aby zalogować się ponownie.", true);
        return;
      }
      setStatus("");
      refreshNotifications();
    }
  });

  document.addEventListener("visibilitychange", () => {
    if (document.hidden) {
      stopPolling();
    } else if (!sessionExpired) {
      refreshNotifications();
      startPolling();
    }
  });

  if (config.initialData) {
    renderItems(config.initialData);
  }
  startPolling();
})();
