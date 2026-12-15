import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { getProgramsApi } from "../../../Api/HrApi/registrationApi";
import i18n from "../../../i18n";
import HrSurveysPage from "./HrSurveysPage";
import * as api from "./hrSurveyApi";
import { damascusDateTimeInput, fromDamascusWallTime } from "./surveyFields";

vi.mock("../../../Api/HrApi/registrationApi", () => ({ getProgramsApi: vi.fn() }));
vi.mock("./hrSurveyApi", () => ({
  countEligibleSurveyTrainees: vi.fn(),
  downloadSurveyExport: vi.fn(),
  getSurvey: vi.fn(),
  previewSurveyHistory: vi.fn(),
  getSurveyAnalytics: vi.fn(),
  listSurveyHistory: vi.fn(),
  listSurveyResponses: vi.fn(),
  listSurveys: vi.fn(),
  saveSurvey: vi.fn(),
  surveyAction: vi.fn(),
}));

const cohort = { id: 7, name: "Winter cohort", lifecycle_phase: "in_progress" };
const previousCohort = { id: 5, name: "Autumn cohort", lifecycle_phase: "in_progress" };
const survey = {
  id: 12,
  title: "Workshop check-in",
  status: "draft",
  revision: 2,
  training_program_id: cohort.id,
  training_program: cohort,
  duration_value: 24,
  duration_unit: "h",
  is_anonymous: true,
  eligible_count: 3,
  questions: [
    { id: 4, prompt: "Was the workshop useful?", required: true, type: "single_choice",
      options: [{ id: 11, label: "Yes" }, { id: 12, label: "No" }] },
  ],
};

function page(data) {
  return { data, current_page: 1, last_page: 1 };
}

function open(path = "/hr/content?tab=surveys") {
  render(<MemoryRouter initialEntries={[path]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
    <HrSurveysPage />
  </MemoryRouter>);
}

beforeEach(async () => {
  await i18n.changeLanguage("en");
  getProgramsApi.mockResolvedValue({ programs: [cohort, previousCohort] });
  api.listSurveys.mockResolvedValue(page([]));
  api.countEligibleSurveyTrainees.mockResolvedValue(3);
});

afterEach(() => {
  cleanup();
  vi.resetAllMocks();
});

it("requires an explicit destination even when only one program is eligible", async () => {
  getProgramsApi.mockResolvedValue({ programs: [cohort] });
  open();
  expect(screen.queryByLabelText("Training cohort")).toBeNull();
  const create = screen.getByRole("button", { name: "New Survey" });
  expect(create.hasAttribute("data-floating-action")).toBe(true);
  await waitFor(() => expect(create.disabled).toBe(false));
  fireEvent.click(create);
  const dialog = within(screen.getByRole("dialog"));
  const program = dialog.getByLabelText("Training cohort");
  expect(program.value).toBe("");
  expect(program.required).toBe(true);
  fireEvent.change(program, { target: { value: "7" } });
  await waitFor(() => expect(api.countEligibleSurveyTrainees).toHaveBeenCalledWith(
    expect.objectContaining({ training_program_id: "7" }), expect.any(AbortSignal),
  ));
});

it("saves an ordered draft and sends its current revision when scheduling in Damascus time", async () => {
  api.getSurvey.mockResolvedValue(survey);
  api.saveSurvey.mockResolvedValue({ ...survey, title: "Revised check-in", revision: 3,
    questions: [{ ...survey.questions[0], options: [...survey.questions[0].options].reverse() }] });
  api.surveyAction.mockResolvedValue({ ...survey, title: "Revised check-in", revision: 4,
    status: "scheduled", opens_at: "2032-01-05T06:00:00Z", closes_at: "2032-01-06T14:00:00Z" });
  open("/hr/content?tab=surveys&survey=12");
  const dialog = await screen.findByRole("dialog");
  const input = await within(dialog).findByRole("textbox", { name: "Survey title" });
  fireEvent.change(input, { target: { value: "Revised check-in" } });
  fireEvent.click(within(dialog).getByRole("button", { name: "Move option 2 up" }));
  expect(within(dialog).getByRole("button", { name: "Publish or Schedule" }).disabled).toBe(true);
  fireEvent.click(within(dialog).getByRole("button", { name: "Save Draft" }));

  expect(api.saveSurvey).toHaveBeenCalledWith(12, expect.objectContaining({
    expected_revision: 2,
    title: "Revised check-in",
    questions: [expect.objectContaining({
      id: 4, options: [{ id: 12, label: "No" }, { id: 11, label: "Yes" }],
    })],
  }), "en");
  await within(dialog).findByText("Survey updated.");
  fireEvent.click(within(dialog).getByRole("button", { name: "Publish or Schedule" }));
  fireEvent.change(within(dialog).getByLabelText("Opening"), { target: { value: "scheduled" } });
  fireEvent.change(within(dialog).getByLabelText("Opening time (Damascus)"), { target: { value: "2032-01-05T09:00" } });
  fireEvent.change(within(dialog).getByLabelText("Closing"), { target: { value: "exact" } });
  fireEvent.change(within(dialog).getByLabelText("Closing time (Damascus)"), { target: { value: "2032-01-06T17:00" } });
  fireEvent.click(within(dialog).getByRole("button", { name: "Schedule" }));

  expect(api.surveyAction).toHaveBeenCalledWith(12, "publish", {
    expected_revision: 3,
    start_mode: "scheduled",
    opens_at: "2032-01-05T06:00:00.000Z",
    closes_at: "2032-01-06T14:00:00.000Z",
  }, "en");
  await within(dialog).findByRole("button", { name: "Return to Draft" });
});

it("filters and previews history before cloning into a fresh editable draft", async () => {
  const source = { ...survey, id: 18, status: "closed", training_program: previousCohort, training_program_id: previousCohort.id };
  const clone = { ...survey, id: 54, revision: 1, source_survey_id: source.id };
  api.listSurveyHistory.mockResolvedValue(page([source]));
  api.previewSurveyHistory.mockImplementation(async (id) => Number(id) === 18 ? source : clone);
  api.getSurvey.mockResolvedValue(clone);
  api.surveyAction.mockResolvedValue(clone);
  open();
  fireEvent.click(screen.getByRole("button", { name: "Reuse Previous Form" }));
  const library = await screen.findByRole("dialog", { name: "Reuse Previous Form" });
  fireEvent.change(within(library).getByLabelText("Training cohort"), { target: { value: "7" } });
  fireEvent.change(within(library).getByLabelText("Search forms from"), { target: { value: "other" } });
  expect(api.listSurveyHistory).toHaveBeenLastCalledWith({
    page: 1, training_program_id: "7", scope: "other",
  }, expect.any(AbortSignal));
  fireEvent.click(await within(library).findByRole("button", { name: "Preview Form" }));
  await within(library).findByText(survey.questions[0].prompt);
  expect(within(library).getByLabelText("Cohort for the new draft").value).toBe("7");
  fireEvent.click(within(library).getByRole("button", { name: "Clone & Edit" }));
  expect(api.surveyAction).toHaveBeenCalledWith(18, "clone", { training_program_id: 7 }, "en");
  const editor = await screen.findByRole("dialog", { name: survey.title });
  expect(within(editor).getByLabelText("Survey title").value).toBe(survey.title);
  expect(within(editor).getByLabelText("Option 1").value).toBe("Yes");
});

it("shows anonymous responses and requests the chosen export", async () => {
  api.getSurvey.mockResolvedValue({ ...survey, status: "closed", published_at: "2026-12-05T06:00:00Z" });
  api.getSurveyAnalytics.mockResolvedValue({
    pending: 2, draft: 0, submitted: 1, excluded: 0, response_rate: 33.3,
    questions: [{ ...survey.questions[0], answered: 1,
      options: [{ id: 11, label: "Yes", count: 1 }, { id: 12, label: "No", count: 0 }] }],
  });
  api.listSurveyResponses.mockResolvedValue(page([{
    id: null, trainee_name: null, trainee_email: null, submitted_at: null,
    answers: [{ question_id: 4, prompt: survey.questions[0].prompt, option_labels: ["Yes"] }],
  }]));
  api.downloadSurveyExport.mockResolvedValue();
  open("/hr/content?tab=surveys&survey=12");

  const analytics = await screen.findByRole("region", { name: "Response Analytics" });
  expect(await within(analytics).findByText("33.3%")).toBeTruthy();
  const disclosure = within(analytics).getByText("Individual responses").parentElement;
  disclosure.open = true;
  fireEvent(disclosure, new Event("toggle", { bubbles: false }));
  expect(await within(analytics).findByText("Anonymous response")).toBeTruthy();
  fireEvent.click(within(analytics).getByRole("button", { name: "Download CSV" }));
  await waitFor(() => expect(api.downloadSurveyExport).toHaveBeenCalledWith(12, "csv", "en", undefined));
});

it("keeps wall-clock dates in Damascus regardless of the browser timezone", () => {
  expect(damascusDateTimeInput(new Date("2026-12-05T06:15:00Z"))).toBe("2026-12-05T09:15");
  expect(fromDamascusWallTime("2026-12-05T09:15")).toBe("2026-12-05T06:15:00.000Z");
});

it("uses the selected department for individual responses and exports", async () => {
  api.getSurvey.mockResolvedValue({ ...survey, is_anonymous: false, status: "closed", published_at: "2026-12-05T06:00:00Z" });
  api.getSurveyAnalytics.mockResolvedValue({
    pending: 0, draft: 0, submitted: 1, excluded: 0, response_rate: 100, questions: [],
    departments: [{ department_snapshot_id: 31, department_snapshot_name: "Engineering" }],
  });
  api.listSurveyResponses.mockResolvedValue(page([]));
  api.downloadSurveyExport.mockResolvedValue();
  open("/hr/content?tab=surveys&survey=12");

  const analytics = await screen.findByRole("region", { name: "Response Analytics" });
  fireEvent.change(await within(analytics).findByRole("combobox"), { target: { value: "31" } });
  const disclosure = within(analytics).getByText("Individual responses").parentElement;
  disclosure.open = true;
  fireEvent(disclosure, new Event("toggle", { bubbles: false }));
  await waitFor(() => expect(api.listSurveyResponses).toHaveBeenLastCalledWith(12, 1, expect.any(AbortSignal), "31"));
  fireEvent.click(within(analytics).getByRole("button", { name: "Download XLSX" }));
  expect(api.downloadSurveyExport).toHaveBeenCalledWith(12, "xlsx", "en", "31");
});
