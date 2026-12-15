import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { MemoryRouter, Route, Routes } from "react-router-dom";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import i18n from "../../i18n";
import TraineeSurveyPage from "./TraineeSurveyPage";
import { getTraineeSurvey, saveSurveyDraft, submitSurvey } from "./traineeSurveyApi";

vi.mock("./traineeSurveyApi", () => ({
  getTraineeSurvey: vi.fn(),
  saveSurveyDraft: vi.fn(),
  submitSurvey: vi.fn(),
}));

const questions = [
  { id: 1, type: "text", prompt: "What can we improve?", required: true },
  { id: 2, type: "number", prompt: "Rate the workshop", ui_variant: "rating_5", required: true },
  { id: 3, type: "single_choice", prompt: "Delivery mode", options: [{ id: 8, label: "Online" }] },
  { id: 4, type: "multiple_choice", prompt: "Topics", options: [{ id: 10, label: "Frontend" }, { id: 11, label: "Backend" }] },
];

function fixture(overrides = {}) {
  return {
    id: 12,
    title: "Workshop survey",
    status: "open",
    participation_status: "pending",
    can_respond: true,
    closes_at: new Date(Date.now() + 3600000).toISOString(),
    questions,
    response: null,
    ...overrides,
  };
}

function mount() {
  render(
    <MemoryRouter initialEntries={["/trainee/surveys/12"]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path="/trainee/surveys/:surveyId" element={<TraineeSurveyPage />} />
        <Route path="/trainee/surveys" element={<p>Survey list</p>} />
      </Routes>
    </MemoryRouter>,
  );
}

beforeEach(() => i18n.changeLanguage("en"));

afterEach(() => {
  cleanup();
  vi.useRealTimers();
  vi.resetAllMocks();
  vi.restoreAllMocks();
});

it("auto-saves a partial draft, then validates and submits the current answers", async () => {
  const survey = fixture({ is_anonymous: true });
  getTraineeSurvey.mockResolvedValue(survey);
  const answers = [{ question_id: 2, numeric_value: "4" }];
  saveSurveyDraft.mockResolvedValue({
    ...survey,
    participation_status: "draft",
    last_saved_at: "2026-12-05T22:30:00+03:00",
    response: { revision: 1, answers },
  });
  submitSurvey.mockResolvedValue({
    ...survey,
    participation_status: "submitted",
    can_respond: false,
    submitted_at: "2026-12-05T22:31:00+03:00",
    response: { revision: null, answers: [] },
  });
  mount();

  const answer = await screen.findByRole("textbox", { name: /what can we improve/i });
  vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
  fireEvent.click(screen.getByRole("radio", { name: "4" }));
  await act(async () => vi.advanceTimersByTimeAsync(1700));
  vi.useRealTimers();
  expect(saveSurveyDraft).toHaveBeenCalledWith("12", { answers, expected_revision: 0 });
  expect(screen.getByText(/draft saved at/i)).toBeTruthy();

  fireEvent.click(screen.getByRole("button", { name: "Submit final response" }));
  expect(screen.getByText("Answer this question before submitting.")).toBeTruthy();
  expect(submitSurvey).not.toHaveBeenCalled();
  fireEvent.change(answer, { target: { value: "More examples" } });
  fireEvent.click(screen.getByRole("radio", { name: "Online" }));
  fireEvent.click(screen.getByRole("checkbox", { name: "Frontend" }));
  fireEvent.click(screen.getByRole("checkbox", { name: "Backend" }));
  fireEvent.click(screen.getByRole("button", { name: "Submit final response" }));
  expect(screen.getByRole("dialog")).toBeTruthy();
  fireEvent.click(screen.getAllByRole("button", { name: "Submit final response" }).at(-1));

  expect(await screen.findByText(/your response was submitted/i)).toBeTruthy();
  expect(screen.queryByRole("textbox")).toBeNull();
  expect(submitSurvey).toHaveBeenCalledWith("12", {
    expected_revision: 1,
    answers: [{ question_id: 1, text_value: "More examples" }, ...answers,
      { question_id: 3, option_ids: [8] }, { question_id: 4, option_ids: [10, 11] }],
  });
});

it("asks before discarding local edits through in-app links", async () => {
  getTraineeSurvey.mockResolvedValue(fixture());
  const confirm = vi.spyOn(window, "confirm").mockReturnValueOnce(false).mockReturnValueOnce(true);
  mount();
  fireEvent.change(await screen.findByRole("textbox"), { target: { value: "Unsaved answer" } });
  fireEvent.click(screen.getByRole("link", { name: "All surveys" }));
  expect(confirm).toHaveBeenCalledTimes(1);
  expect(screen.queryByText("Survey list")).toBeNull();
  fireEvent.click(screen.getByRole("link", { name: "All surveys" }));
  expect(await screen.findByText("Survey list")).toBeTruthy();
});

it("makes an expired draft read-only even if the API last reported it open", async () => {
  getTraineeSurvey.mockResolvedValue(fixture({
    closes_at: new Date(Date.now() - 1000).toISOString(),
    participation_status: "draft",
    response: { revision: 1, answers: [{ question_id: 1, text_value: "Previous draft" }] },
  }));
  mount();
  const answer = await screen.findByRole("textbox");
  expect(answer.value).toBe("Previous draft");
  expect(answer.closest("fieldset").disabled).toBe(true);
  expect(screen.queryByRole("button", { name: "Save draft" })).toBeNull();
});

it("picks up an extended deadline without discarding local edits", async () => {
  // Keep the zero-delay expiry poll from racing the two explicit focus refreshes.
  vi.useFakeTimers();
  const original = fixture({ closes_at: new Date(Date.now() - 1000).toISOString() });
  getTraineeSurvey.mockResolvedValueOnce(fixture()).mockResolvedValue(fixture({
    closes_at: new Date(Date.now() + 7200000).toISOString(),
    response: { revision: 2, answers: [{ question_id: 1, text_value: "Other device" }] },
  }));
  await act(async () => { mount(); });
  const answer = screen.getByRole("textbox");
  fireEvent.change(answer, { target: { value: "Local edits" } });
  await act(async () => { fireEvent.focus(window); });
  expect(answer.value).toBe("Local edits");

  getTraineeSurvey.mockResolvedValueOnce(original);
  await act(async () => { fireEvent.focus(window); });
  expect(answer.closest("fieldset").disabled).toBe(true);

  await act(async () => { fireEvent.focus(window); });
  expect(answer.closest("fieldset").disabled).toBe(false);
  expect(answer.value).toBe("Local edits");
});
