import { afterEach, expect, it } from "vitest";
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import i18n from "../../../i18n";
import PortfolioTimeline, { calendarAxis } from "./PortfolioTimeline";

const day = (value) => Date.parse(value) / 86400000;
afterEach(cleanup);

it("uses actual calendar lengths across leap months and inclusive endpoints", () => {
  const axis = calendarAxis(day("2024-02-29"), day("2024-04-01"), "month");
  expect(axis.ticks.map(({ day, next }) => next - day)).toEqual([29, 31, 30]);
  expect(calendarAxis(day("2024-02-29"), day("2024-02-29"), "week").until).toBe(day("2024-03-01"));
});

it.each([
  ["twoMonths", ["2024-11-01", "2025-01-01", "2025-03-01"]],
  ["halfYear", ["2024-07-01", "2025-01-01", "2025-07-01"]],
  ["year", ["2024-01-01", "2025-01-01", "2026-01-01"]],
])("aligns the %s scale to the calendar across New Year", (scale, boundaries) => {
  const axis = calendarAxis(day("2024-12-15"), day("2025-01-01"), scale);
  expect([...axis.ticks.map((tick) => tick.day), axis.until]).toEqual(boundaries.map(day));
});

it("links the program name separately from the stage toggle and preserves the timeline links", async () => {
  await i18n.changeLanguage("en");
  render(<MemoryRouter><PortfolioTimeline programs={[{
    id: 8, name: "Feb intake", phase: "upcoming", registration_start: "2024-02-01", registration_end: "2024-02-10",
    start_date: "2024-02-29", end_date: "2024-02-29", completion_date: "2024-03-01",
    applicants: 11, enrollments: 3, active: 3, completed: 0,
  }]} today="2024-02-22" linkNames programLink={(id, tab) => `/program/${id}/${tab}`} /></MemoryRouter>);
  const scale = screen.getByRole("combobox", { name: "Timeline scale" });
  expect([...scale.options].map((option) => option.value)).toEqual(["week", "month", "twoMonths", "halfYear", "year"]);
  expect(scale.value).toBe("month");
  fireEvent.change(scale, { target: { value: "year" } });
  expect(screen.getByText("2024")).toBeTruthy();
  expect(screen.getByRole("link", { name: "Feb intake", exact: true }).getAttribute("href")).toBe("/program/8/overview");
  const row = screen.getByRole("button", { name: "Stages for Feb intake" });
  expect(row.getAttribute("aria-expanded")).toBe("false");
  row.focus();
  fireEvent.click(row);
  expect(row.getAttribute("aria-expanded")).toBe("true");
  expect(document.activeElement).toBe(row);
  const register = screen.getAllByRole("link", { name: /Feb intake · Registration/ })[0];
  expect(register.getAttribute("href")).toBe("/program/8/recruitment");
  const training = screen.getAllByRole("link", { name: /Feb intake · Training · 1 day/ })[0];
  expect(training.getAttribute("href")).toBe("/program/8/overview");
  fireEvent.focus(training);
  expect(screen.getByRole("tooltip").textContent).toContain("Applicants 11");
  fireEvent.keyDown(training, { key: "Escape" });
  expect(screen.queryByRole("tooltip")).toBeNull();
});
