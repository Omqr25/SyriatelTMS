import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import SearchFilterBar from "./SearchFilterBar";

vi.mock("react-i18next", () => ({ useTranslation: () => ({ t: (key) => key }) }));

afterEach(cleanup);

it("supports search-only mode with a controlled clear action", () => {
  const onChange = vi.fn();
  render(<SearchFilterBar search={{ label: "Find", value: "Sample", onChange }} />);
  expect(screen.queryByRole("button", { name: "searchFilter.filters" })).toBeNull();
  fireEvent.click(screen.getByRole("button", { name: "searchFilter.clearSearch" }));
  expect(onChange).toHaveBeenCalledWith("");
  expect(document.activeElement).toBe(screen.getByRole("searchbox", { name: "Find" }));
});

it("supports filter-only mode with an initially collapsed panel", () => {
  const onReset = vi.fn();
  render(<SearchFilterBar onReset={onReset}><label><input type="checkbox" /> Active</label></SearchFilterBar>);
  const toggle = screen.getByRole("button", { name: "searchFilter.filters" });
  expect(screen.queryByRole("searchbox")).toBeNull();
  expect(screen.queryByRole("checkbox")).toBeNull();
  fireEvent.click(toggle);
  fireEvent.click(screen.getByRole("button", { name: "action.reset" }));
  expect(onReset).toHaveBeenCalledOnce();
  fireEvent.keyDown(screen.getByRole("checkbox"), { key: "Escape" });
  expect(toggle.getAttribute("aria-expanded")).toBe("false");
  expect(document.activeElement).toBe(toggle);
});
