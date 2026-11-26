function getOpenNavigationMenu() {
  return document.querySelector("nav[popover]:popover-open");
}

document.addEventListener("focusin", (event) => {
  const menu = getOpenNavigationMenu();
  if (!menu || menu.contains(event.target)) return;
  const trigger = document.querySelector(`[popovertarget="${menu.id}"]`);
  if (event.target !== trigger) menu.hidePopover();
});

window.matchMedia("(width >= 64rem)").addEventListener("change", () => getOpenNavigationMenu()?.hidePopover());
window.addEventListener("pageshow", (event) => {
  if (event.persisted) getOpenNavigationMenu()?.hidePopover();
});

// Obsługa uszkodzonych plakatów TMDB w widokach renderowanych przez PHP.
document.querySelectorAll("img[data-poster]").forEach((image) => {
  const fallback = image.parentElement?.querySelector("[data-poster-fallback]");
  if (!fallback) return;

  const showFallback = () => {
    image.hidden = true;
    fallback.hidden = false;
  };

  image.addEventListener("error", showFallback, { once: true });
  if (image.complete && image.naturalWidth === 0 && !image.hidden) {
    showFallback();
  }
});
