import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import { MemoryRouter, Route, Routes } from "react-router-dom";
import i18n from "../../i18n";
import EvaluationEditor from "./EvaluationEditor";
import EvaluationResult from "./EvaluationResult";
import { createEvaluationApi, getEvaluationFormApi } from "../../Api/SupervisorApi/supervisorApi";

vi.mock("../../Api/SupervisorApi/supervisorApi", () => ({
  createEvaluationApi: vi.fn(),
  createReEvaluationApi: vi.fn(),
  getEvaluationFormApi: vi.fn(),
}));

const names = ["Technical Knowledge Acquisition", "Practical Application of Skills", "Problem-Solving and Troubleshooting",
  "Quality of Technical Deliverables", "Learning Progress and Skill Development", "Communication and Teamwork",
  "Professional Attitude and Commitment"];

const criteria = names.map((name, index) => ({
  id: index + 1, name_en: name, name_ar: "معيار " + (index + 1), weight: "1.0000",
  description_en: index === 0 ? "Understanding of concepts, tools, technologies, and procedures covered during training." : `Official description ${index + 1}`,
  description_ar: `وصف المعيار ${index + 1}`,
}));

const dataset = { catalog_token: "configuration", criteria, date: "2026-12-01",
  profile: { trainee_name: "Test Intern", supervisor_name: "Test Supervisor", department: "Engineering" } };

afterEach(() => {
  cleanup();
  vi.resetAllMocks();
  vi.restoreAllMocks();
});

async function open(locale = "en") {
  await i18n.changeLanguage(locale);
  getEvaluationFormApi.mockResolvedValue({ data: dataset });
  render(
    <MemoryRouter initialEntries={["/supervisor/trainees/1/evaluate"]}>
      <Routes>
        <Route path="/supervisor/trainees/:id/evaluate" element={<EvaluationEditor />} />
        <Route path="/supervisor/evaluations" element={<p>Evaluations</p>} />
      </Routes>
    </MemoryRouter>,
  );
  return screen.findByRole("table");
}

function completeRatings(table, values) {
  const dropdowns = within(table).getAllByRole("combobox");
  dropdowns.forEach((select, index) => fireEvent.change(select, { target: { value: String(values[index] ?? 4) } }));
  fireEvent.change(screen.getByRole("combobox", { name: "Potential for Hiring" }), { target: { value: "no" } });
}

it("numbers each criterion, uses, blank numeric dropdowns and confirms the weighted score without exposing weights", async () => {
  const table = await open();
  expect(within(table).getAllByRole("columnheader").map((el) => el.textContent)).toEqual([
    "#", "Criterion", "Rating", "Notes",
  ]);
  const dropdowns = within(table).getAllByRole("combobox");
  expect(dropdowns).toHaveLength(7);
  for (const select of dropdowns) {
    expect(select.value).toBe("");
    expect(within(select).getAllByRole("option").map((opt) => opt.textContent)).toEqual(["Select rating", "1", "2", "3", "4", "5"]);
  }
  expect(screen.queryByText(criteria[0].description_en)).toBeNull();
  expect(screen.getAllByText("—")).toHaveLength(2);
  const ratings = [4, 5, 3, 4, 5, 4, 5];
  ratings.slice(0, -1).forEach((value, index) => {
    fireEvent.change(dropdowns[index], { target: { value: String(value) } });
  });
  expect(screen.getAllByText("—")).toHaveLength(2);
  fireEvent.change(dropdowns[6], { target: { value: "5" } });
  expect(screen.getByText("4.29 / 5")).toBeTruthy();
  expect(screen.getByText("85.71%")).toBeTruthy();
  fireEvent.change(dropdowns[0], { target: { value: "5" } });
  expect(screen.getByText("4.43 / 5")).toBeTruthy();
  expect(screen.getByText("88.57%")).toBeTruthy();
  expect(screen.queryByText("85.71%")).toBeNull();
  fireEvent.change(dropdowns[0], { target: { value: "4" } });
  fireEvent.change(screen.getByRole("combobox", { name: "Potential for Hiring" }), { target: { value: "no" } });
  fireEvent.click(screen.getByRole("button", { name: "Submit Evaluation" }));
  const dialog = screen.getByRole("dialog");
  expect(within(dialog).getByText("Criteria completed: 7")).toBeTruthy();
  expect(within(dialog).getByText("4.29 / 5")).toBeTruthy();
  expect(within(dialog).getByText("85.71%")).toBeTruthy();
  expect(screen.queryByText(/weight/i)).toBeNull();
  createEvaluationApi.mockResolvedValue({});
  fireEvent.click(within(dialog).getByRole("button", { name: "Confirm Submission" }));
  await screen.findByText("Evaluations");
  expect(createEvaluationApi).toHaveBeenCalledWith("1", {
    catalog_token: "configuration",
    answers: ratings.map((rating, index) => ({ criterion_id: index + 1, rating, note: null })),
    general_notes: null,
    potential_for_hiring: false,
  }, "en");
});

it("shows each criterion description in an overlay and preserves draft answers on dismissal", async () => {
  const table = await open();
  const rating = within(table).getAllByRole("combobox")[0];
  const note = within(table).getAllByRole("textbox")[0];
  fireEvent.change(rating, { target: { value: "2" } });
  fireEvent.change(note, { target: { value: "Entered note" } });
  for (const criterion of criteria) {
    const trigger = within(table).getByRole("button", { name: `What to Assess: ${criterion.name_en}` });
    fireEvent.click(trigger);
    const description = screen.getByText(criterion.description_en);
    expect(screen.getByText("What to Assess")).toBeTruthy();
    expect(table.contains(description)).toBe(false);
    expect(trigger.getAttribute("aria-expanded")).toBe("true");
    fireEvent.pointerDown(note);
    expect(screen.queryByText(criterion.description_en)).toBeNull();
  }
  fireEvent.click(within(table).getAllByRole("button")[0]);
  fireEvent.keyDown(document, { key: "Escape" });
  expect(screen.queryByText(criteria[0].description_en)).toBeNull();
  expect(rating.value).toBe("2");
  expect(note.value).toBe("Entered note");
});

it("requires a note for a low rating and guards Cancel and browser unload", async () => {
  const table = await open();
  completeRatings(table, [2]);
  fireEvent.click(screen.getByRole("button", { name: "Submit Evaluation" }));
  expect(screen.queryByRole("dialog")).toBeNull();
  expect(within(table).getByRole("textbox", { name: "Notes for Technical Knowledge Acquisition" }).getAttribute("aria-invalid")).toBe("true");
  const confirm = vi.spyOn(window, "confirm").mockReturnValue(false);
  fireEvent.click(screen.getByRole("button", { name: "Back to evaluations" }));
  expect(confirm).toHaveBeenCalledWith("Discard the unsaved evaluation?");
  const unload = new Event("beforeunload", { cancelable: true });
  window.dispatchEvent(unload);
  expect(unload.defaultPrevented).toBe(true);
});

it("requires an explicit reload after a catalog conflict", async () => {
  const table = await open();
  completeRatings(table, []);
  createEvaluationApi.mockRejectedValue({ response: { status: 409, data: { message: "Configuration changed" } } });
  fireEvent.click(screen.getByRole("button", { name: "Submit Evaluation" }));
  fireEvent.click(screen.getByRole("button", { name: "Confirm Submission" }));
  await screen.findByRole("alert");
  expect(screen.getByRole("button", { name: "Submit Evaluation" }).disabled).toBe(true);
  fireEvent.click(screen.getByRole("button", { name: "Reload form" }));
  const refreshed = await screen.findByRole("table");
  expect(within(refreshed).getAllByRole("combobox")[0].value).toBe("");
  expect(getEvaluationFormApi).toHaveBeenCalledTimes(2);
});

it("renders Arabic and RTL using the bilingual criterion fields", async () => {
  const table = await open("ar");
  expect(document.documentElement.dir).toBe("rtl");
  expect(within(table).getByText("معيار 1")).toBeTruthy();
  const info = within(table).getByRole("button", { name: "ما يجب تقييمه: معيار 1" });
  fireEvent.click(info);
  expect(screen.getByText("وصف المعيار 1").parentElement.dir).toBe("rtl");
});

it("shares the saved result and only renders hiring for staff", async () => {
  await i18n.changeLanguage("en");
  const evaluation = {
    ...dataset, overall_rating: "4.00", score: "80.00", potential_for_hiring: false,
    indicators: [{ id: 1, name: names[0], rating: 4, notice: "Saved criterion note" }],
  };
  const page = render(<EvaluationResult evaluation={evaluation} showHiring />);
  expect(screen.getByText("Potential for Hiring")).toBeTruthy();
  expect(screen.getByText("No")).toBeTruthy();
  expect(screen.getByText("Saved criterion note")).toBeTruthy();
  page.rerender(<EvaluationResult evaluation={evaluation} />);
  expect(screen.queryByText("Potential for Hiring")).toBeNull();
  expect(screen.queryByText("What to Assess")).toBeNull();
  expect(screen.getByText("Saved criterion note")).toBeTruthy();
});

it("keeps answers attached to their criterion when sorting the editor", async () => {
  const table = await open();
  const rating = within(table).getAllByRole("combobox")[0];
  fireEvent.change(rating, { target: { value: "4" } });
  fireEvent.click(within(table).getByRole("button", { name: "Criterion" }));
  expect(within(table).getAllByRole("combobox").at(-1)).toBe(rating);
  expect(rating.value).toBe("4");
  fireEvent.click(within(table).getByRole("button", { name: "Rating" }));
  expect(within(table).getAllByRole("combobox")[0]).toBe(rating);
});
