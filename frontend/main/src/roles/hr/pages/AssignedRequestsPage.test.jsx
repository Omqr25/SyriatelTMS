import React from "react";
import { MemoryRouter, useLocation } from "react-router-dom";
import {
  render,
  act,
  screen,
  fireEvent,
  waitFor,
  cleanup,
} from "@testing-library/react";
import { beforeEach, afterEach, expect, it, vi } from "vitest";
import AssignedRequestsPage from "./AssignedRequestsPage";
import useAssign from "../../../hooks/HrHooks/useAssigned";
import { createInterviewApi, getInterviewAvailability } from "../../../Api/HrApi/interviewApi";
import { toast } from "react-toastify";
vi.mock("../../../hooks/HrHooks/useAssigned");
vi.mock("../../../Api/HrApi/interviewApi", () => ({
  createInterviewApi: vi.fn(),
  getInterviewAvailability: vi.fn(),
}));
vi.mock("react-toastify", () => ({
  toast: { error: vi.fn(), success: vi.fn() },
}));
vi.mock("react-i18next", () => ({
  useTranslation: () => ({ t: (key, options) => options?.count ? `${options.count} min` : key, i18n: { language: "en" } }),
}));
const row = {
  id: 42,
  name: "Alice",
  status: "qualified",
  supervisors: { id: 7, name: "Supervisor" },
};
let refresh;
const workingDate = "2030-07-14";
const slot = (time, available = true) => ({ date: workingDate, time, available });
beforeEach(() => {
  vi.resetAllMocks();
  getInterviewAvailability.mockResolvedValue({ slots: [slot("10:00"), slot("10:15")], alternatives: [] });
  refresh = vi.fn().mockResolvedValue({ data: [] });
  useAssign.mockReturnValue({
    loading: false,
    assigned: [row],
    error: null,
    getAssigned: refresh,
  });
});
afterEach(cleanup);
function Location() {
  const location = useLocation();
  return (
    <div data-testid="location">{location.pathname + location.search}</div>
  );
}
function renderPage(url = "/hr/assigned-requests?schedule=42") {
  return render(
    <MemoryRouter initialEntries={[url]}>
      <Location />
      <AssignedRequestsPage />
    </MemoryRouter>,
  );
}
it("opens the selected qualified applicant and consumes the scheduling link", async () => {
  renderPage();
  expect(await screen.findByRole("dialog")).toBeTruthy();
  expect(screen.getByLabelText("applicants.supervisorName").value).toBe("7");
  expect(screen.getByTestId("location").textContent).toBe(
    "/hr/assigned-requests",
  );
  fireEvent.click(screen.getByRole("button", { name: "action.close" }));
  await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
});
it.each(["assigned", "accepted", "active", "missing"])(
  "does not open stale scheduling links for %s",
  async (status) => {
    useAssign.mockReturnValue({
      loading: false,
      assigned: status === "missing" ? [] : [{ ...row, status }],
      error: null,
      getAssigned: refresh,
    });
    renderPage();
    await waitFor(() =>
      expect(toast.error).toHaveBeenCalledWith("assigned.scheduleUnavailable"),
    );
    expect(screen.queryByRole("dialog")).toBeNull();
  },
);
it("waits for the assigned list before selecting the applicant", async () => {
  useAssign.mockReturnValue({
    loading: true,
    assigned: [],
    error: null,
    getAssigned: refresh,
  });
  const view = renderPage();
  expect(toast.error).not.toHaveBeenCalled();
  useAssign.mockReturnValue({
    loading: false,
    assigned: [row],
    error: null,
    getAssigned: refresh,
  });
  view.rerender(
    <MemoryRouter initialEntries={["/hr/assigned-requests?schedule=42"]}>
      <Location />
      <AssignedRequestsPage />
    </MemoryRouter>,
  );
  expect(await screen.findByRole("dialog")).toBeTruthy();
});
it("blocks Friday and Saturday and lets HR save a corrected working date", async () => {
  createInterviewApi.mockResolvedValueOnce({ message: "Scheduled" });
  renderPage();
  await screen.findByRole("dialog");
  const date = screen.getByLabelText("applicants.interviewDate");
  const time = screen.getByLabelText("applicants.interviewTime");
  const save = screen.getByRole("button", { name: "applicants.confirmInterview" });

  for (const weekendDate of ["2030-07-12", "2030-07-13"]) {
    fireEvent.change(date, { target: { value: weekendDate } });
    expect(screen.getByRole("alert").textContent).toBe("applicants.interviewNonWorkingDay");
    expect(save.disabled).toBe(true);
    fireEvent.click(save);
  }
  expect(createInterviewApi).not.toHaveBeenCalled();
  expect(getInterviewAvailability).not.toHaveBeenCalled();

  fireEvent.change(date, { target: { value: workingDate } });
  await screen.findByRole("option", { name: "10:00 AM" });
  fireEvent.change(time, { target: { value: "10:00" } });
  expect(screen.queryByRole("alert")).toBeNull();
  expect(save.disabled).toBe(false);
  expect(time.value).toBe("10:00");
  fireEvent.click(save);
  await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
  expect(createInterviewApi).toHaveBeenCalledOnce();
});

it("keeps entered data on a conflict, refreshes the grid, and books only a confirmed alternative", async () => {
  getInterviewAvailability.mockResolvedValueOnce({ slots: [slot("10:00"), slot("10:15")], alternatives: [] })
    .mockResolvedValueOnce({ slots: [slot("10:00", false), slot("10:15")], alternatives: [] });
  createInterviewApi
    .mockRejectedValueOnce({
      response: { data: { message: "Supervisor has another appointment", data: { reason: "interview_conflict" } } },
    })
    .mockResolvedValueOnce({ message: "Scheduled" });
  renderPage();
  await screen.findByRole("dialog");
  fireEvent.change(screen.getByLabelText("applicants.interviewDate"), {
    target: { value: workingDate },
  });
  await screen.findByRole("option", { name: "10:00 AM" });
  fireEvent.change(screen.getByLabelText("applicants.interviewTime"), {
    target: { value: "10:00" },
  });
  fireEvent.change(screen.getByLabelText("applicants.interviewLocation"), {
    target: { value: "HQ" },
  });
  const confirm = screen.getByRole("button", { name: "applicants.confirmInterview" });
  fireEvent.click(confirm);
  expect((await screen.findByRole("alert")).textContent).toBe("Supervisor has another appointment");
  expect(screen.getByLabelText("applicants.interviewLocation").value).toBe(
    "HQ",
  );
  expect(confirm.disabled).toBe(true);
  fireEvent.click(await screen.findByRole("button", { name: "10:15 AM" }));
  expect(createInterviewApi).toHaveBeenCalledOnce();
  fireEvent.click(confirm);
  await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
  expect(createInterviewApi).toHaveBeenLastCalledWith(42, {
    trainer_id: "7",
    time: `${workingDate} 10:15`,
    duration_minutes: 30,
    location: "HQ",
  }, "en");
  expect(refresh).toHaveBeenCalledWith(true);
  expect(toast.success).toHaveBeenCalledWith("applicants.toast.interviewScheduled");
});

it("refreshes availability on duration change and ignores an older response", async () => {
  let resolveOriginal;
  getInterviewAvailability.mockImplementationOnce(() => new Promise((resolve) => { resolveOriginal = resolve; }))
    .mockResolvedValueOnce({ slots: [slot("09:00"), slot("10:00", false)], alternatives: [] });
  renderPage();
  await screen.findByRole("dialog");
  fireEvent.change(screen.getByLabelText("applicants.interviewDate"), { target: { value: workingDate } });
  expect(screen.getByRole("radio", { name: "30 min" }).checked).toBe(true);
  const oldSignal = getInterviewAvailability.mock.calls[0][2];
  fireEvent.click(screen.getByRole("radio", { name: "45 min" }));
  await screen.findByRole("option", { name: "9:00 AM" });
  expect(oldSignal.aborted).toBe(true);
  expect(screen.getByRole("option", { name: "applicants.interviewUnavailableSlot" }).disabled).toBe(true);
  await act(async () => resolveOriginal({ slots: [slot("08:30")], alternatives: [] }));
  expect(screen.queryByRole("option", { name: "8:30 AM" })).toBeNull();
  fireEvent.change(screen.getByLabelText("applicants.interviewTime"), { target: { value: "09:00" } });
  expect(screen.getByText("9:45 AM")).toBeTruthy();
});
