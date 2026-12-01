import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import { getAllEvaluationApi } from "../../../Api/HrApi/hrApi";
import i18n from "../../../i18n";
import EvaluationsPage from "./EvaluationsPage";

vi.mock("../../../Api/HrApi/hrApi", () => ({ getAllEvaluationApi: vi.fn() }));

afterEach(cleanup);

it.each([
  ["en", "Overall Score (out of 5)"],
  ["ar", "الدرجة الإجمالية (من ٥)"],
])("shows ratings and legacy placeholders in both HR tables in %s", async (locale, header) => {
  await i18n.changeLanguage(locale);
  const rows = [
    { id: 1, name: "Current result", overall_rating: "4.29", score: "85.71" },
    { id: 2, name: "Current legacy", overall_rating: null, score: "78.00" },
    { id: 3, name: "Historical result", overall_rating: "4.50", score: "90.00", historical: true },
    { id: 4, name: "Historical legacy", overall_rating: null, score: "81.00", historical: true },
  ];
  getAllEvaluationApi.mockResolvedValue({
    data: rows.map((row) => ({
      ...row,
      profile: { trainee_name: row.name, supervisor_name: "Supervisor", department: "Engineering" },
      training_program_id: 17,
    })),
  });

  const { container } = render(<EvaluationsPage />);
  await screen.findByText("Current result");
  const history = container.querySelector("details");
  expect(history.open).toBe(false);
  history.open = true;

  const [currentTable, historicalTable] = screen.getAllByRole("table");
  for (const [table, saved, legacy] of [[currentTable, rows[0], rows[1]], [historicalTable, rows[2], rows[3]]]) {
    expect(within(table).getByRole("columnheader", { name: header })).toBeTruthy();
    expect(within(table).getByText(`${saved.overall_rating} / 5`)).toBeTruthy();
    expect(within(table).queryByText(saved.score)).toBeNull();
    expect(within(within(table).getByRole("row", { name: new RegExp(legacy.name) })).getByText("—")).toBeTruthy();
    expect(within(table).queryByText(legacy.score)).toBeNull();
    fireEvent.click(within(within(table).getByRole("row", { name: new RegExp(saved.name) })).getByRole("button"));
    const dialog = screen.getByRole("dialog");
    expect(within(dialog).getByText(`${saved.overall_rating} / 5`)).toBeTruthy();
    expect(within(dialog).getByText(`${saved.score}%`)).toBeTruthy();
    fireEvent.keyDown(document, { key: "Escape" });
  }
});
