import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import { getAllEvaluationApi } from "../../../Api/HrApi/hrApi";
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
    { id: 1, name: "Current result", overall_rating: "4.29", score: "85.71" },
    { id: 2, name: "Current legacy", overall_rating: null, score: "78.00" },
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
  expect(table.getByText(`${saved.overall_rating} / 5`)).toBeTruthy();
  expect(table.queryByText(saved.score)).toBeNull();
  expect(within(table.getByRole("row", { name: new RegExp(legacy.name) })).getByText("—")).toBeTruthy();
  expect(table.queryByText(legacy.score)).toBeNull();
  fireEvent.click(within(table.getByRole("row", { name: new RegExp(saved.name) })).getByRole("button"));
  const dialog = screen.getByRole("dialog");
  expect(within(dialog).getByText(`${saved.overall_rating} / 5`)).toBeTruthy();
  expect(within(dialog).getByText(`${saved.score}%`)).toBeTruthy();
});
