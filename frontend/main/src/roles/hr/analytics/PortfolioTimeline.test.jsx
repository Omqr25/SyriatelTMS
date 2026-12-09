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

it("provides keyboard toggles, tooltip dismissal, and stage-specific links", async () => {
  await i18n.changeLanguage("en");
  render(<MemoryRouter><PortfolioTimeline programs={[{
    id: 8, name: "Feb intake", phase: "upcoming", registration_start: "2024-02-01", registration_end: "2024-02-10",
    start_date: "2024-02-29", end_date: "2024-02-29", completion_date: "2024-03-01",
    applicants: 11, enrollments: 3, active: 3, completed: 0,
  }]} today="2024-02-22" programLink={(id, tab) => `/program/${id}/${tab}`} /></MemoryRouter>);
  const row = screen.getByRole("button", { name: "Feb intake" });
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
