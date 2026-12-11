function getOpenNavigationMenu() {
  try {
    return document.querySelector("nav[popover]:popover-open");
  } catch {
    return null;
  }
}

document.addEventListener("focusin", (event) => {
  const menu = getOpenNavigationMenu();
  if (!menu || menu.contains(event.target)) return;
  const trigger = document.querySelector(`[popovertarget="${menu.id}"]`);
  if (event.target !== trigger && typeof menu.hidePopover === "function") menu.hidePopover();
});

const desktopNavQuery = window.matchMedia("(min-width: 64rem)");
if (typeof desktopNavQuery.addEventListener === "function") {
  desktopNavQuery.addEventListener("change", () => {
    const openMenu = getOpenNavigationMenu();
    if (openMenu && typeof openMenu.hidePopover === "function") openMenu.hidePopover();
  });
}
window.addEventListener("pageshow", (event) => {
  if (event.persisted) {
    const openMenu = getOpenNavigationMenu();
    if (openMenu && typeof openMenu.hidePopover === "function") openMenu.hidePopover();
  }
});

if (new URLSearchParams(location.search).get("demo") === "guest") {
  document.querySelectorAll("[data-account-link]").forEach((link) => { link.hidden = true; });
  document.querySelectorAll("[data-ranking-link]").forEach((link) => {
    const url = new URL(link.href);
    url.searchParams.set("demo", "guest");
    link.href = url.href;
  });
}
