import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import { getApplicantAnswers, supplementAnswers } from "../../../Api/HrApi/applicantsApi";
import ApplicantAnswers from "./ApplicantAnswers";

vi.mock("../../../Api/HrApi/applicantsApi", () => ({ getApplicantAnswers: vi.fn(), supplementAnswers: vi.fn() }));
vi.mock("react-i18next", () => ({ useTranslation: () => ({ t: (key) => key === "applicationForm.optionSeparator" ? ", " : key }) }));

afterEach(cleanup);

it("renders saved prompts and choice labels while preserving numeric zero", async () => {
  getApplicantAnswers.mockResolvedValue({ application_form_id: 18, answers: [
    { question_id: 1, prompt: "Experience", numeric_value: "0.0000", text_value: null, options: [] },
    { question_id: 2, prompt: "Preferred areas", numeric_value: null, text_value: null, options: [
      { id: 1, label: "Support" }, { id: 2, label: "Operations" },
    ] },
  ] });

  render(<ApplicantAnswers applicationId={5} />);
  expect(await screen.findByText("Experience")).toBeTruthy();
  expect(screen.getByText("0.0000")).toBeTruthy();
  expect(screen.getByText("Support, Operations")).toBeTruthy();
});

it("leaves pre-feature records without an additional-answer section", async () => {
  getApplicantAnswers.mockResolvedValue({ application_form_id: null, answers: [] });
  render(<ApplicantAnswers applicationId={4} />);
  await waitFor(() => expect(screen.queryByRole("status")).toBeNull());
  expect(screen.queryByRole("region")).toBeNull();
});

it.each([
  ["text", "Hello", { text_value: "Hello" }],
  ["number", "0", { numeric_value: "0" }],
  ["single_choice", "11", { option_ids: [11] }],
  ["multiple_choice", "11", { option_ids: [11] }],
])("adds just the missing %s value with an explicit source", async (type, input, payload) => {
  const saved = vi.fn();
  const original = { question_id: 8, prompt: "Original", text_value: "Saved", options: [] };
  getApplicantAnswers.mockResolvedValue({
    application_form_id: 18, answers: [original],
    missing_questions: [{ id: 9, type, prompt: "New question", options: [{ id: 11, label: "Option A" }] }],
  });
  supplementAnswers.mockResolvedValue({ application_form_id: 18, answers: [original], missing_questions: [] });
  const { container } = render(<ApplicantAnswers applicationId={5} onSaved={saved} />);
  expect(await screen.findByText("reuse.incomplete")).toBeTruthy();
  expect(screen.getAllByRole("button", { name: "reuse.complete" })).toHaveLength(1);
  fireEvent.click(screen.getByRole("button", { name: "reuse.complete" }));
  const control = container.querySelector('[name="value"]');
  if (type === "multiple_choice") fireEvent.click(control);
  else fireEvent.change(control, { target: { value: input } });
  const source = container.querySelector('[name="source"]');
  expect(source.value).toBe("");
  fireEvent.change(source, { target: { value: "phone" } });
  fireEvent.click(screen.getByRole("button", { name: "common:action.save" }));
  await waitFor(() => expect(saved).toHaveBeenCalledTimes(1));
  expect(supplementAnswers).toHaveBeenCalledWith(5, [{ question_id: 9, ...payload }], "phone");
  expect(screen.queryByText("reuse.incomplete")).toBeNull();
  expect(screen.getByText("Saved")).toBeTruthy();
});

it("keeps historical answers read-only", async () => {
  getApplicantAnswers.mockResolvedValue({
    application_form_id: 12, answers: [], missing_questions: [{ id: 3, type: "text", prompt: "Notes" }],
  });
  render(<ApplicantAnswers applicationId={8} />);
  expect(await screen.findByText("reuse.incomplete")).toBeTruthy();
  expect(screen.queryByRole("button")).toBeNull();
});

it("keeps all saved answers when the first response arrives last", async () => {
  const saved = vi.fn();
  const questions = [1, 2].map(id => ({ id, prompt: 'Question ' + id, type: 'text' }));
  const answers = questions.map(({ id, prompt }) => ({ question_id: id, prompt, text_value: 'Answer ' + id }));
  const form = { application_form_id: 18 };
  getApplicantAnswers.mockResolvedValue({ ...form, answers: [], missing_questions: questions });
  let finishFirst;
  supplementAnswers.mockReturnValueOnce(new Promise(resolve => { finishFirst = resolve; }))
    .mockResolvedValueOnce({ ...form, answers, missing_questions: [] });
  const { container } = render(<ApplicantAnswers applicationId={5} onSaved={saved} />);
  for (const button of await screen.findAllByRole("button", { name: "reuse.complete" })) fireEvent.click(button);
  container.querySelectorAll("form").forEach((editor, index) => {
    fireEvent.change(editor.elements.value, { target: { value: answers[index].text_value } });
    fireEvent.change(editor.elements.source, { target: { value: "email" } });
    fireEvent.submit(editor);
  });
  await screen.findByText("Answer 2");
  finishFirst({ ...form, answers: [answers[0]], missing_questions: [questions[1]] });
  await waitFor(() => expect(saved).toHaveBeenCalledTimes(2));
  expect(screen.getByText("Answer 2")).toBeTruthy();
  expect(screen.queryByText("reuse.incomplete")).toBeNull();
});
