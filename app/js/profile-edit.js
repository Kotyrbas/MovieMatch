(() => {
  const tr = typeof window.mmTr === "function" ? window.mmTr : (pl) => pl;
  // 1. Podgląd zdjęcia profilowego na żywo w edit_profile.php
  const avatarInput = document.querySelector("#profile-avatar-input");
  const avatarImg = document.querySelector("#avatar-preview-img");
  const avatarFallback = document.querySelector("#avatar-preview-fallback");
  const avatarError = document.querySelector("#avatar-upload-error");
  const removeCheckbox = document.querySelector("#profile-remove-avatar");

  const MAX_BYTES = 2 * 1024 * 1024;
  const ALLOWED_TYPES = new Set(["image/jpeg", "image/png", "image/webp"]);

  if (avatarInput && avatarImg && avatarFallback) {
    const initialSrc = avatarImg.getAttribute("src") || "";

    avatarInput.addEventListener("change", () => {
      if (avatarError) {
        avatarError.textContent = "";
        avatarError.hidden = true;
      }

      const file = avatarInput.files && avatarInput.files[0];
      if (!file) return;

      if (!ALLOWED_TYPES.has(file.type)) {
        avatarInput.value = "";
        if (avatarError) {
          avatarError.textContent = tr(
            "Dozwolone są wyłącznie zdjęcia JPG, PNG lub WebP.",
            "Only JPG, PNG, or WebP images are allowed.",
          );
          avatarError.hidden = false;
        }
        return;
      }

      if (file.size > MAX_BYTES) {
        avatarInput.value = "";
        if (avatarError) {
          avatarError.textContent = tr(
            "Zdjęcie jest zbyt duże. Maksymalny rozmiar to 2 MB.",
            "Image is too large. Maximum size is 2 MB.",
          );
          avatarError.hidden = false;
        }
        return;
      }

      if (removeCheckbox) {
        removeCheckbox.checked = false;
      }

      const reader = new FileReader();
      reader.addEventListener("load", () => {
        if (typeof reader.result === "string") {
          avatarImg.src = reader.result;
          avatarImg.hidden = false;
          avatarFallback.hidden = true;
        }
      });
      reader.readAsDataURL(file);
    });

    removeCheckbox?.addEventListener("change", () => {
      if (removeCheckbox.checked) {
        avatarInput.value = "";
        avatarImg.hidden = true;
        avatarFallback.hidden = false;
      } else if (initialSrc) {
        avatarImg.src = initialSrc;
        avatarImg.hidden = false;
        avatarFallback.hidden = true;
      }
    });
  }

  // 2. Licznik znaków opisu (bio)
  const bioInput = document.querySelector("#profile-bio");
  const bioCounter = document.querySelector("#profile-bio-counter");
  if (bioInput && bioCounter) {
    const updateCount = () => {
      bioCounter.textContent = `${bioInput.value.length}/500`;
    };
    updateCount();
    bioInput.addEventListener("input", updateCount);
  }

  // 3. Kopiowanie nicku Discord jednym kliknięciem na profile.php
  for (const btn of document.querySelectorAll("[data-copy-social]")) {
    btn.addEventListener("click", async () => {
      const value = btn.dataset.copySocial || "";
      const feedback = btn.querySelector("[data-copy-feedback]");
      if (!value) return;
      try {
        await navigator.clipboard.writeText(value);
        if (feedback) {
          feedback.textContent = tr("Skopiowano!", "Copied!");
          setTimeout(() => {
            feedback.textContent = tr("Kopiuj", "Copy");
          }, 1800);
        }
      } catch {
        if (feedback) {
          feedback.textContent = value;
        }
      }
    });
  }
})();
