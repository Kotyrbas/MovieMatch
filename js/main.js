
// Konfigurację źródła danych dodaj tutaj po uzgodnieniu żądań z zespołem PHP.
const homeData = createHomeDataSource();
const recommendation = document.querySelector("#recommendation");
const filmTitle = document.querySelector("#film-title");
const filmMatch = document.querySelector("#film-match");
const filmMeta = document.querySelector("#film-meta");
const filmReason = document.querySelector("#film-reason");
const filmCover = document.querySelector("#film-cover");
const mobileCover = document.querySelector("#film-mobile");
const recommendationStatus = document.querySelector("#recommendation-status");
const nextFilm = document.querySelector("#next-film");
const groupList = document.querySelector("#group-list");
const groupStatus = document.querySelector("#group-status");
const groupCard = document.querySelector("#group-card");

const desktopLayout = window.matchMedia("(width >= 64rem)");
const profileToggle = document.querySelector("#profile-toggle");
const profileMenu = document.querySelector("#profile-menu");
const profilePanels = Array.from(profileMenu.querySelectorAll("[data-profile-panel]"));
const mobileNavigation = document.querySelector("#mobile-navigation");
const searchInput = document.querySelector("#title-query");
const dialog = document.querySelector("#home-dialog");
const dialogTitle = document.querySelector("#dialog-title");
const dialogDescription = document.querySelector("#dialog-description");
const dialogOptions = document.querySelector("#dialog-options");
const dialogClose = document.querySelector("#dialog-close");

let currentFilmId = null;
let filmRevision = 0;
let loadingRecommendation = false;
let groups = [];
let profileLevel = 0;
let activeMobileToggle = null;
let dialogReturnFocus = null;
let dialogRevision = 0;

function setRecommendationStatus(message, visible) {
  recommendationStatus.classList.toggle("sr-only", !visible);
  recommendationStatus.textContent = message;
}

function showFilm(film) {
  currentFilmId = film.id;
  filmRevision++;
  filmTitle.textContent = film.title;
  filmMatch.textContent = film.match ?? "";
  filmMatch.hidden = !film.match;
  filmMeta.textContent = film.meta;
  filmReason.textContent = film.reason ?? "";
  filmReason.hidden = !film.reason;
  mobileCover.srcset = film.mobileCover ?? film.cover;
  filmCover.src = film.cover;
  filmCover.alt = film.alt;
  recommendation.hidden = false;
  setRecommendationStatus([film.title, film.match].filter(Boolean).join(". "), false);
}

async function loadRecommendation() {
  if (loadingRecommendation) return;

  const revision = filmRevision;
  loadingRecommendation = true;
  nextFilm.setAttribute("aria-disabled", "true");
  recommendation.setAttribute("aria-busy", "true");
  setRecommendationStatus("Ładowanie propozycji…", true);

  try {
    const film = await homeData.recommendation(currentFilmId);
    if (revision !== filmRevision) return;

    if (film) {
      showFilm(film);
    } else {
      const message = currentFilmId ? "Brak kolejnych propozycji." : "Brak propozycji filmowych.";
      setRecommendationStatus(message, true);
    }
  } catch {
    if (revision === filmRevision) setRecommendationStatus("Nie udało się pobrać propozycji.", true);
  } finally {
    loadingRecommendation = false;
    recommendation.removeAttribute("aria-busy");
    nextFilm.removeAttribute("aria-disabled");
  }
}

function renderGroup(group) {
  const card = groupCard.content.cloneNode(true);
  const button = card.querySelector("[data-group-id]");
  const summary = card.querySelector("[data-group-summary]");

  button.dataset.groupId = group.id;
  card.querySelector("[data-group-name]").textContent = group.name;
  summary.textContent = group.summary;

  if (group.temporary) {
    button.classList.add("lg:px-5");
    summary.classList.add("lg:tracking-[-0.025em]");
  } else {
    button.classList.add("lg:px-6", "lg:gap-5");
    summary.classList.add("lg:text-base");
  }

  return card;
}

async function loadGroups() {
  groupList.setAttribute("aria-busy", "true");
  groupStatus.textContent = "Ładowanie grup…";
  groupStatus.hidden = false;

  try {
    const result = await homeData.groups();
    groupList.replaceChildren(...result.map(renderGroup));
    groups = result;
    groupList.hidden = groups.length === 0;
    groupStatus.hidden = groups.length > 0;
    groupStatus.textContent = groups.length ? "" : "Nie masz jeszcze grup.";
    return groups;
  } catch {
    groupStatus.textContent = "Nie udało się pobrać grup.";
    return null;
  } finally {
    groupList.removeAttribute("aria-busy");
  }
}

function setProfileLevel(level, focusTarget) {
  profileLevel = level;

  profilePanels.forEach((panel, index) => {
    panel.hidden = index > level;
    panel.toggleAttribute("data-current", index === level);
  });

  profileMenu.querySelectorAll("button[aria-controls]").forEach((button) => {
    button.setAttribute("aria-expanded", String(Number(button.dataset.profileLevel) <= level));
  });

  if (focusTarget) {
    focusTarget.focus();
  } else if (!profileMenu.hidden) {
    profilePanels[level].querySelector("ul button").focus();
  }
}

function closeProfile(restoreFocus = false) {
  profileMenu.hidden = true;
  profileToggle.setAttribute("aria-expanded", "false");
  setProfileLevel(0);

  if (restoreFocus) profileToggle.focus();
}

function goBackInProfile() {
  if (profileLevel === 0) {
    closeProfile(true);
    return;
  }

  const parentButton = profilePanels[profileLevel - 1].querySelector("button[aria-controls]");
  setProfileLevel(profileLevel - 1, parentButton);
}

function closeMobileMenu(restoreFocus = false) {
  if (!activeMobileToggle) return;

  document.getElementById(activeMobileToggle.getAttribute("aria-controls")).hidden = true;
  activeMobileToggle.setAttribute("aria-expanded", "false");
  if (restoreFocus) activeMobileToggle.focus();
  activeMobileToggle = null;
}

function closeMobileMenuOutside(target) {
  if (activeMobileToggle && !mobileNavigation.contains(target) && !target.closest("[data-mobile-menu]")) {
    closeMobileMenu();
  }
}

function toggleMobileMenu(button) {
  if (activeMobileToggle === button) {
    closeMobileMenu(true);
    return;
  }

  closeProfile();
  closeMobileMenu();
  activeMobileToggle = button;
  const menu = document.getElementById(button.getAttribute("aria-controls"));
  menu.hidden = false;
  button.setAttribute("aria-expanded", "true");
  menu.querySelector("button").focus();
}

function showDialog(title, description, trigger, options = []) {
  if (!dialog.open) {
    dialogReturnFocus = profileMenu.contains(trigger)
      ? profileToggle
      : activeMobileToggle ?? trigger;

    closeProfile();
    closeMobileMenu();
  }

  dialogTitle.textContent = title;
  dialogDescription.textContent = description;
  dialogOptions.hidden = options.length === 0;
  dialogOptions.replaceChildren();

  for (const option of options) {
    const item = document.createElement("li");
    const button = document.createElement("button");
    button.type = "button";
    button.className = "panel-action flex-col items-start border border-line bg-page";
    button.textContent = option.label;

    if (option.summary) {
      const summary = document.createElement("span");
      summary.className = "text-sm leading-5 text-muted";
      summary.textContent = option.summary;
      button.append(summary);
    }

    button.addEventListener("click", option.onSelect);
    item.append(button);
    dialogOptions.append(item);
  }

  if (!dialog.open) dialog.showModal();
  dialogClose.focus();
  return ++dialogRevision;
}

function showGroup(group, trigger) {
  showDialog(
    group.name,
    `${group.summary}. To przykładowa grupa. Pokój i wspólne dopasowanie będą dostępne po podłączeniu backendu.`,
    trigger,
  );
}

function showCreateGroup(trigger) {
  showDialog("Utwórz grupę", "Wybierz typ, aby zobaczyć, jak działa grupa. Tworzenie grup jest jeszcze niedostępne.", trigger, [
    {
      label: "Grupa stała",
      summary: "Uczestnicy mogą wracać do tej samej grupy.",
      onSelect: () => showDialog("Grupa stała", "To podgląd typu grupy. Zapisywanie grupy wymaga połączenia z backendem."),
    },
    {
      label: "Grupa tymczasowa",
      summary: "Usuwa się po 6 godzinach nieaktywności.",
      onSelect: () => showDialog("Grupa tymczasowa", "Grupa jest usuwana po 6 godzinach nieaktywności. Zapisywanie grupy wymaga połączenia z backendem."),
    },
  ]);
}

const unavailableDetails = {
  "Dodaj do grupy": "Wysyłanie zaproszeń wymaga działającego pokoju i kont użytkowników.",
  "Dodaj stałą grupę": "To podgląd typu grupy. Zapisywanie grupy wymaga połączenia z backendem.",
  "Dodaj tymczasową": "Grupa jest usuwana po 6 godzinach nieaktywności. Zapisywanie grupy wymaga połączenia z backendem.",
  "Zarządzaj grupą": "Zarządzanie uczestnikami będzie dostępne w działającym pokoju.",
  "Ustawienia konta": "Ustawienia konta będą dostępne po podłączeniu logowania.",
  "Wyloguj się": "Strona główna działa w trybie demonstracyjnym, bez aktywnej sesji.",
  "Koło fortuny": "Funkcja niedostępna w tej wersji.",
};

// Wyniki pojawiają się tylko w oknie otwartym dla tego zapytania.
document.querySelector("#title-search").addEventListener("submit", async (event) => {
  event.preventDefault();
  const query = searchInput.value.trim();

  if (!normalizeTitle(query)) {
    searchInput.focus();
    return;
  }

  const title = "Wyniki wyszukiwania";
  const revision = showDialog(title, "Wyszukiwanie tytułów…", searchInput);

  try {
    const results = await homeData.searchTitles(query);
    if (!dialog.open || revision !== dialogRevision) return;

    showDialog(
      title,
      results.length
        ? "Wyniki z danych demonstracyjnych. Wybierz film, aby pokazać go na stronie głównej."
        : "Brak pasujących tytułów. Spróbuj zmienić zapytanie.",
      searchInput,
      results.map((film) => ({
        label: film.title,
        summary: film.meta,
        onSelect: () => {
          showFilm(film);
          dialog.close();
        },
      })),
    );
  } catch {
    if (dialog.open && revision === dialogRevision) {
      showDialog(title, "Nie udało się pobrać wyników. Spróbuj ponownie.", searchInput);
    }
  }
});

nextFilm.addEventListener("click", loadRecommendation);

document.querySelector("#group-session").addEventListener("click", async (event) => {
  const trigger = event.currentTarget;
  const revision = showDialog("Wybierz grupę", "Ładowanie grup…", trigger);
  const availableGroups = await groupsReady;
  if (!dialog.open || revision !== dialogRevision) return;

  let description = "Wybierz przykładową grupę, aby zobaczyć jej informacje.";
  if (!availableGroups) description = "Nie udało się pobrać grup.";
  else if (!availableGroups.length) description = "Nie masz jeszcze grup.";

  showDialog("Wybierz grupę", description, trigger, [
    ...(availableGroups ?? []).map((group) => ({
      label: group.name,
      summary: group.summary,
      onSelect: () => showGroup(group),
    })),
    { label: "Utwórz grupę", onSelect: () => showCreateGroup() },
  ]);
});

document.addEventListener("click", (event) => {
  const target = event.target;
  const button = target.closest("button");

  if (!profileMenu.hidden && !profileMenu.contains(target) && button !== profileToggle) {
    closeProfile();
  }

  closeMobileMenuOutside(target);

  if (!button) {
    if (mobileNavigation.contains(target) && target.closest("a")) closeMobileMenu();
    return;
  }

  if (button === profileToggle) {
    if (profileMenu.hidden) {
      closeMobileMenu();
      profileMenu.hidden = false;
      profileToggle.setAttribute("aria-expanded", "true");
      setProfileLevel(0);
    } else {
      closeProfile(true);
    }
  } else if (button.hasAttribute("data-profile-level")) {
    const nextLevel = Number(button.dataset.profileLevel);
    if (nextLevel <= profileLevel) {
      const previousLevel = button.hasAttribute("aria-controls") ? nextLevel - 1 : nextLevel;
      const parentButton = profilePanels[previousLevel].querySelector("button[aria-controls]");
      setProfileLevel(previousLevel, parentButton);
    } else {
      setProfileLevel(nextLevel);
    }
  } else if (button.hasAttribute("data-mobile-toggle")) {
    toggleMobileMenu(button);
  } else if (button.hasAttribute("data-create-group")) {
    showCreateGroup(button);
  } else if (button.dataset.groupId) {
    const group = groups.find((item) => String(item.id) === button.dataset.groupId);
    if (group) showGroup(group, button);
  } else if (button.dataset.unavailable) {
    const feature = button.dataset.unavailable;
    showDialog(feature, unavailableDetails[feature] ?? "Ta podstrona nie jest jeszcze dostępna w podglądzie strony głównej.", button);
  }
});

document.addEventListener("focusin", (event) => closeMobileMenuOutside(event.target));

document.addEventListener("keydown", (event) => {
  if (event.key !== "Escape" || dialog.open) return;

  if (!profileMenu.hidden) {
    event.preventDefault();
    goBackInProfile();
  } else if (activeMobileToggle) {
    event.preventDefault();
    closeMobileMenu(true);
  }
});

desktopLayout.addEventListener("change", () => {
  closeMobileMenu();
  if (!profileMenu.hidden) closeProfile(true);
});

dialogClose.addEventListener("click", () => dialog.close());

dialog.addEventListener("click", (event) => {
  if (event.target !== dialog) return;

  const bounds = dialog.getBoundingClientRect();
  if (event.clientX < bounds.left || event.clientX > bounds.right ||
      event.clientY < bounds.top || event.clientY > bounds.bottom) {
    dialog.close();
  }
});

dialog.addEventListener("close", () => {
  if (dialog.open || !dialogReturnFocus) return;

  const nextFocus = dialogReturnFocus.getClientRects().length ? dialogReturnFocus : profileToggle;
  nextFocus.focus();
  dialogReturnFocus = null;
});

const groupsReady = loadGroups();
loadRecommendation();
