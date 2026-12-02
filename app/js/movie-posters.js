function showMoviePoster(image, fallback, source = image.getAttribute("src")) {
  const setVisibility = (loaded) => {
    image.removeAttribute("data-poster-loading");
    image.hidden = !loaded;
    fallback.hidden = loaded;
  };

  image.onload = () => setVisibility(true);
  image.onerror = () => setVisibility(false);

  if (!source) {
    image.removeAttribute("src");
    setVisibility(false);
    return;
  }

  const newSource = image.getAttribute("src") !== source;
  if (!newSource && image.complete && (image.naturalWidth > 0 || image.loading !== "lazy")) {
    setVisibility(image.naturalWidth > 0);
    return;
  }

  image.hidden = false;
  image.setAttribute("data-poster-loading", "");
  fallback.hidden = false;
  if (newSource) image.src = source;
}

document.querySelectorAll("img[data-poster]").forEach((image) => {
  const fallback = image.parentElement.querySelector("[data-poster-fallback]");
  if (fallback) showMoviePoster(image, fallback);
});
