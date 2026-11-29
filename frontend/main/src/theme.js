import { useState } from "react";

const storageKey = "syriatel:theme";

export function initializeTheme() {
  let savedTheme;
  try {
    savedTheme = localStorage.getItem(storageKey);
  } catch {
    // The toggle still works when browser storage is unavailable.
  }
  const systemTheme = window.matchMedia("(prefers-color-scheme: dark)").matches ? "dark" : "light";
  document.documentElement.dataset.theme = savedTheme === "dark" || savedTheme === "light" ? savedTheme : systemTheme;
}

export function useThemePreference() {
  const [dark, setDark] = useState(() => document.documentElement.dataset.theme === "dark");

  function toggleTheme() {
    const next = dark ? "light" : "dark";
    document.documentElement.dataset.theme = next;
    setDark(next === "dark");
    try {
      localStorage.setItem(storageKey, next);
    } catch {
      // Keep the selection for this page.
    }
  }

  return { dark, toggleTheme };
}
