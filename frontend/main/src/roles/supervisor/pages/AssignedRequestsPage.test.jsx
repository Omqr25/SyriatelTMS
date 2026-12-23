import { MemoryRouter } from "react-router-dom";
import { afterEach, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { getApplicantAnswers } from "../../../Api/HrApi/applicantsApi";
import { getMyAssignApi } from "../../../Api/SupervisorApi/assignedApi";
import AssignedRequestsPage from "./AssignedRequestsPage";

vi.mock("../../../Api/HrApi/applicantsApi", () => ({ getApplicantAnswers: vi.fn() }));
vi.mock("../../../Api/SupervisorApi/assignedApi", () => ({
  getMyAssignApi: vi.fn(),
  TrainerAcceptOrRejectApplicationApi: vi.fn(),
}));
vi.mock("react-i18next", () => ({ useTranslation: () => ({ t: (key) => key }) }));

afterEach(cleanup);

it("shows the submitted question and choice in the assigned application details", async () => {
  getMyAssignApi.mockResolvedValue({ data: [{
    id: 42, full_name: "Sample Applicant", status: "assigned", gpa: 85,
    birth_date: "2001-01-01", submission_date: "2030-01-06",
  }] });
  getApplicantAnswers.mockResolvedValue({ application_form_id: 18, answers: [
    { question_id: 3, prompt: "Preferred topic", numeric_value: null, text_value: null, options: [
      { id: 8, label: "Networks" },
    ] },
  ] });

  render(<MemoryRouter><AssignedRequestsPage /></MemoryRouter>);
  fireEvent.click(await screen.findByRole("button", { name: "action.viewDetails" }));

  const details = within(await screen.findByRole("dialog"));
  expect(await details.findByText("Preferred topic")).toBeTruthy();
  expect(details.getByText("Networks")).toBeTruthy();
  expect(getApplicantAnswers).toHaveBeenCalledWith(42, expect.any(AbortSignal));
});

it("keeps details and files available while limiting screening to eligible rows", async () => {
  getMyAssignApi.mockResolvedValue({ data: [
    { id: 1, full_name: "Eligible", status: "assigned", can_screen: true },
    { id: 2, full_name: "Locked", status: "assigned", can_screen: false },
    { id: 3, full_name: "Reviewed", status: "qualified", can_screen: false },
  ] });
  getApplicantAnswers.mockResolvedValue({ answers: [] });
  render(<MemoryRouter><AssignedRequestsPage /></MemoryRouter>);

  const views = await screen.findAllByRole("button", { name: "action.viewDetails" });
  expect(views).toHaveLength(3);
  expect(screen.getAllByRole("button", { name: "assigned.accept" })).toHaveLength(1);
  expect(screen.getAllByRole("button", { name: "assigned.reject" })).toHaveLength(1);
  fireEvent.click(within(screen.getByText("Reviewed").closest("tr")).getByRole("button", { name: "action.viewDetails" }));
  const details = within(await screen.findByRole("dialog"));
  expect(details.getByRole("button", { name: "label.cv" })).toBeTruthy();
  expect(details.queryByText("applicants.scheduleInterview")).toBeNull();
  expect(getApplicantAnswers).toHaveBeenCalledWith(3, expect.any(AbortSignal));
});
