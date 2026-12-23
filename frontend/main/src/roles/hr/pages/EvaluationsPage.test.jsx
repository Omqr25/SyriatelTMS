import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import { getAllEvaluationApi } from "../../../Api/HrApi/hrApi";
import badge from "../../../components/ui/Badge.module.css";
import i18n from "../../../i18n";
import { MemoryRouter } from "react-router-dom";
import EvaluationsPage from "./EvaluationsPage";

vi.mock("../../../Api/HrApi/hrApi", () => ({ getAllEvaluationApi: vi.fn() }));

afterEach(cleanup);

it.each([
  ["en", "Overall Score (out of 5)"],
  ["ar", "الدرجة الإجمالية (من ٥)"],
])("shows ratings and legacy placeholders in the operational HR table in %s", async (locale, header) => {
  await i18n.changeLanguage(locale);
  const rows = [
    { id: 1, name: "Current result", potential_for_hiring: true, overall_rating: "4.29", score: "85.71" },
    { id: 2, name: "Current legacy", potential_for_hiring: false, overall_rating: null, score: "78.00" },
  ];
  getAllEvaluationApi.mockResolvedValue({
    data: rows.map((row) => ({
      ...row,
      profile: { trainee_name: row.name, supervisor_name: "Supervisor", department: "Engineering" },
      training_program_id: 17,
    })),
  });

  render(<MemoryRouter><EvaluationsPage /></MemoryRouter>);
  await screen.findByText("Current result");
  const [saved, legacy] = rows;
  const table = within(screen.getByRole("table"));
  expect(table.getByRole("columnheader", { name: header })).toBeTruthy();
  expect(table.getByText(locale === "en" ? "Yes" : "نعم").classList.contains(badge.green)).toBe(true);
  expect(table.getByText(locale === "en" ? "No" : "لا").classList.contains(badge.red)).toBe(true);
  expect(table.getByRole("columnheader", { name: locale === "en" ? "Employability" : "إمكانية التوظيف" })).toBeTruthy();
  expect(table.getByText(`${saved.overall_rating} / 5`)).toBeTruthy();
  expect(table.queryByText(saved.score)).toBeNull();
  expect(within(table.getByRole("row", { name: new RegExp(legacy.name) })).getByText("—")).toBeTruthy();
  expect(table.queryByText(legacy.score)).toBeNull();
  fireEvent.click(within(table.getByRole("row", { name: new RegExp(saved.name) })).getByRole("button"));
  const dialog = screen.getByRole("dialog");
  expect(within(dialog).getByText(`${saved.overall_rating} / 5`)).toBeTruthy();
  expect(within(dialog).getByText(`${saved.score}%`)).toBeTruthy();
});

it("paginates filtered results and resets to page one when the answer changes", async () => {
  await i18n.changeLanguage("en");
  getAllEvaluationApi.mockImplementation(async ({ employability = "all" }) => ({
    data: Array.from({ length: 11 }, (_, i) => ({
      id: i + 1, profile: { trainee_name: `${employability} result ${i + 1}`, department: "IT", supervisor_name: "Trainer" },
      overall_rating: "4.00", potential_for_hiring: { yes: true, no: false, unspecified: null }[employability],
    })),
  }));
  render(<MemoryRouter><EvaluationsPage /></MemoryRouter>);
  const filter = screen.getByRole("combobox", { name: "Employability" });
  expect(Array.from(filter.options, option => option.text)).toEqual(["All", "Yes", "No", "Not specified"]);
  const missing = await screen.findByRole("row", { name: /all result 11 / });
  expect(within(missing).getByText("—")).toBeTruthy();
  for (const value of ["yes", "no", "unspecified", ""]) {
    fireEvent.change(filter, { target: { value } });
    const first = await screen.findByText(`${value || "all"} result 11`);
    expect(getAllEvaluationApi.mock.lastCall[0]).toEqual(value ? { employability: value } : {});
    if (value === "unspecified") expect(within(first.closest("tr")).getByText("—")).toBeTruthy();
    fireEvent.click(screen.getByRole("button", { name: "2" }));
    expect(screen.getByText(`${value || "all"} result 1`)).toBeTruthy();
  }
});
