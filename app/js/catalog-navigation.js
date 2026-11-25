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
