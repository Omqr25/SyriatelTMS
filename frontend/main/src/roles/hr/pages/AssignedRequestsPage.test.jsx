import React from "react";
import { MemoryRouter, useLocation } from "react-router-dom";
import {
  render,
  screen,
  fireEvent,
  waitFor,
  cleanup,
} from "@testing-library/react";
import { beforeEach, afterEach, expect, it, vi } from "vitest";
import AssignedRequestsPage from "./AssignedRequestsPage";
import ScheduleInterviewModal from "../components/ScheduleInterviewModal";
import useAssign from "../../../hooks/HrHooks/useAssigned";
import { createInterviewApi, rescheduleInterviewApi } from "../../../Api/HrApi/interviewApi";
import { toast } from "react-toastify";
vi.mock("../../../hooks/HrHooks/useAssigned");
vi.mock("../../../Api/HrApi/interviewApi", () => ({
  createInterviewApi: vi.fn(),
  rescheduleInterviewApi: vi.fn(),
}));
vi.mock("react-toastify", () => ({
  toast: { error: vi.fn(), success: vi.fn() },
}));
vi.mock("react-i18next", () => ({
  useTranslation: () => ({ t: (key) => key, i18n: { language: "en" } }),
}));
const row = {
  id: 42,
  name: "Alice",
  status: "qualified",
  supervisors: { id: 7, name: "Supervisor" },
};
let refresh;
beforeEach(() => {
  vi.clearAllMocks();
  vi.setSystemTime(new Date("2026-12-03T07:11:10Z"));
  refresh = vi.fn().mockResolvedValue({ data: [] });
  useAssign.mockReturnValue({
    loading: false,
    assigned: [row],
    error: null,
    getAssigned: refresh,
  });
});
afterEach(() => {
  cleanup();
  vi.useRealTimers();
});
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
  expect(screen.getByRole("button", { name: /applicants.supervisorName Supervisor/ })).toBeTruthy();
  expect(screen.getByRole("button", { name: /applicants.interviewDuration applicants.interviewDurations.30/ })).toBeTruthy();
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
it("checks Damascus dates and times, and shows validation after blur", async () => {
  renderPage();
  await screen.findByRole("dialog");
  const date = screen.getByLabelText("applicants.interviewDate");
  const time = screen.getByLabelText("applicants.interviewTime");
  const save = screen.getByRole("button", { name: "applicants.confirmInterview" });

  expect(date.min).toBe("2026-12-03");
  expect(save.disabled).toBe(true);
  fireEvent.change(date, { target: { value: "2026-12-03" } });
  expect(time.min).toBe("10:12");
  fireEvent.change(time, { target: { value: "10:11" } });
  expect(screen.queryByRole("alert")).toBeNull();
  fireEvent.blur(time);
  expect(screen.getByRole("alert").textContent).toBe("applicants.interviewValidation.pastTime");
  expect(save.disabled).toBe(true);

  fireEvent.change(time, { target: { value: "10:15" } });
  for (const weekendDate of ["2026-12-04", "2026-12-05"]) {
    fireEvent.change(date, { target: { value: weekendDate } });
    fireEvent.blur(date);
    expect(screen.getByRole("alert").textContent).toBe("applicants.interviewValidation.nonWorkingDay");
    expect(save.disabled).toBe(true);
    fireEvent.submit(save.form);
  }
  fireEvent.change(date, { target: { value: "2026-12-06" } });
  for (const invalid of ["08:29", "15:01", "10:00:30"]) {
    fireEvent.change(time, { target: { value: invalid } });
    expect(save.disabled).toBe(true);
    fireEvent.submit(save.form);
  }
  expect(createInterviewApi).not.toHaveBeenCalled();
  for (const valid of ["08:30", "15:00", "10:15"]) {
    fireEvent.change(time, { target: { value: valid } });
    expect(save.disabled).toBe(false);
  }

  expect(screen.queryByRole("alert")).toBeNull();
  expect(save.disabled).toBe(false);
  expect(screen.getByText("Sunday, Dec 6")).toBeTruthy();
  expect(screen.getByText(/10:15.*10:45/)).toBeTruthy();
});

it("offers eight duration choices and supports arrows, Enter, Escape and outside dismissal", async () => {
  renderPage();
  await screen.findByRole("dialog");
  const trigger = screen.getByRole("button", { name: /^applicants.interviewDuration / });
  fireEvent.keyDown(trigger, { key: "ArrowDown" });
  let list = screen.getByRole("listbox");
  expect(document.activeElement).toBe(list);
  expect(screen.getAllByRole("option")).toHaveLength(8);
  expect(screen.getByRole("option", { selected: true }).textContent).toBe("applicants.interviewDurations.30");

  fireEvent.keyDown(list, { key: "ArrowDown" });
  fireEvent.keyDown(list, { key: "Enter" });
  expect(trigger.textContent).toBe("applicants.interviewDurations.45");
  expect(trigger.getAttribute("aria-expanded")).toBe("false");
  expect(document.activeElement).toBe(trigger);

  fireEvent.click(trigger);
  list = screen.getByRole("listbox");
  fireEvent.keyDown(list, { key: "Escape" });
  expect(screen.getAllByRole("dialog")).toHaveLength(1);
  expect(trigger.getAttribute("aria-expanded")).toBe("false");

  fireEvent.click(trigger);
  fireEvent.pointerDown(screen.getByLabelText("applicants.interviewLocation"));
  expect(screen.queryByRole("listbox")).toBeNull();
});

it("searches a long supervisor list by department and selects a keyboard result", async () => {
  useAssign.mockReturnValue({
    loading: false,
    assigned: [{
      ...row,
      supervisors: Array.from({ length: 7 }, (_, index) => ({
        id: index + 10, name: `Supervisor ${index}`, department: { name: index === 4 ? "Engineering" : "Operations" },
      })),
    }],
    error: null,
    getAssigned: refresh,
  });
  renderPage();
  await screen.findByRole("dialog");
  const trigger = screen.getByRole("button", { name: /^applicants.supervisorName/ });
  fireEvent.click(trigger);
  const search = screen.getByRole("combobox");
  expect(document.activeElement).toBe(search);
  fireEvent.change(search, { target: { value: "Engineering" } });
  expect(screen.getAllByRole("option")).toHaveLength(1);
  expect(screen.getByRole("option").textContent).toContain("Engineering");
  fireEvent.keyDown(search, { key: "Enter" });
  expect(trigger.textContent).toBe("Supervisor 4");
  expect(screen.queryByRole("listbox")).toBeNull();
});

it("preserves the form on conflict, blocks duplicate submission, then sends one duration", async () => {
  let rejectBooking;
  createInterviewApi
    .mockImplementationOnce(() => new Promise((_resolve, reject) => { rejectBooking = reject; }))
    .mockResolvedValueOnce({ message: "Scheduled" });
  renderPage();
  await screen.findByRole("dialog");
  const save = screen.getByRole("button", { name: "applicants.confirmInterview" });
  fireEvent.change(screen.getByLabelText("applicants.interviewDate"), { target: { value: "2026-12-06" } });
  fireEvent.change(screen.getByLabelText("applicants.interviewTime"), { target: { value: "10:00" } });
  fireEvent.change(screen.getByLabelText("applicants.interviewLocation"), { target: { value: " HQ " } });
  const duration = screen.getByRole("button", { name: /^applicants.interviewDuration / });
  fireEvent.click(duration);
  fireEvent.click(screen.getByRole("option", { name: "applicants.interviewDurations.90" }));
  expect(screen.getByText(/10:00.*11:30/)).toBeTruthy();
  fireEvent.click(save);
  fireEvent.submit(save.closest("form"));
  expect(createInterviewApi).toHaveBeenCalledOnce();
  expect(save.disabled).toBe(true);

  rejectBooking({ response: { data: { message: "Supervisor has another appointment" } } });
  expect((await screen.findByRole("alert")).textContent).toBe("Supervisor has another appointment");
  expect(duration.textContent).toBe("applicants.interviewDurations.90");
  expect(screen.getByLabelText("applicants.interviewLocation").value).toBe(" HQ ");

  fireEvent.click(save);
  await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
  expect(createInterviewApi).toHaveBeenLastCalledWith(42, {
    trainer_id: "7", time: "2026-12-06 10:00", duration_minutes: 90, location: "HQ",
  }, "en");
  expect(refresh).toHaveBeenCalledWith(true);
  expect(toast.success).toHaveBeenCalledWith("applicants.toast.interviewScheduled");
});

it("returns focus to the opener and confirms before discarding from the backdrop", async () => {
  renderPage("/hr/assigned-requests");
  const opener = screen.getByRole("button", { name: "applicants.scheduleInterview" });
  fireEvent.click(opener);
  let dialog = await screen.findByRole("dialog");
  fireEvent.keyDown(document.activeElement, { key: "Escape" });
  expect(screen.queryByRole("dialog")).toBeNull();
  expect(document.activeElement).toBe(opener);

  fireEvent.click(opener);
  dialog = await screen.findByRole("dialog");
  fireEvent.change(screen.getByLabelText("applicants.interviewLocation"), { target: { value: "Branch" } });
  fireEvent.mouseDown(dialog.parentElement);
  fireEvent.mouseUp(dialog.parentElement);
  expect(screen.getAllByRole("dialog")).toHaveLength(2);
});

it("lets HR open the map defaulted to current location, adjust pin, and submit coordinates", async () => {
  createInterviewApi.mockResolvedValue({ message: "Scheduled" });
  const originalGeo = navigator.geolocation;
  Object.defineProperty(navigator, "geolocation", {
    configurable: true,
    value: {
      getCurrentPosition: vi.fn((success) => success({ coords: { latitude: 33.5189123, longitude: 36.2812345 } })),
    },
  });

  try {
    renderPage();
    await screen.findByRole("dialog");

    fireEvent.click(screen.getByRole("button", { name: "applicants.pickOnMap" }));
    expect(await screen.findByText("33.51891, 36.28123")).toBeTruthy();

    fireEvent.change(screen.getByLabelText("applicants.interviewDate"), { target: { value: "2026-12-06" } });
    fireEvent.change(screen.getByLabelText("applicants.interviewTime"), { target: { value: "10:00" } });
    fireEvent.change(screen.getByLabelText("applicants.interviewLocation"), { target: { value: "Damascus Office" } });

    fireEvent.click(screen.getByRole("button", { name: "applicants.confirmInterview" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(createInterviewApi).toHaveBeenCalledWith(42, {
      trainer_id: "7",
      time: "2026-12-06 10:00",
      duration_minutes: 30,
      location: "Damascus Office",
      latitude: 33.5189123,
      longitude: 36.2812345,
    }, "en");
  } finally {
    Object.defineProperty(navigator, "geolocation", { configurable: true, value: originalGeo });
  }
});

it("opens the map in a full-screen dialog and closes only the map on Escape, backdrop click, or Confirm", async () => {
  renderPage();
  const interviewDialog = await screen.findByRole("dialog");
  fireEvent.change(screen.getByLabelText("applicants.interviewLocation"), { target: { value: "Damascus Office" } });

  const openMapButton = screen.getByRole("button", { name: "applicants.pickOnMap" });
  openMapButton.focus();
  fireEvent.click(openMapButton);

  let mapDialog = screen.getByRole("dialog", { name: "applicants.mapPickerTitle" });
  expect(screen.getAllByRole("dialog")).toHaveLength(2);
  expect(screen.getByRole("button", { name: "applicants.useCurrentLocation" })).toBeTruthy();
  expect(screen.getByRole("button", { name: "applicants.confirmLocation" })).toBeTruthy();
  expect(screen.getByRole("button", { name: "applicants.closeMap" })).toBeTruthy();

  // Pressing Escape closes only the map dialog and restores focus to the Open map button.
  fireEvent.keyDown(document.activeElement, { key: "Escape" });
  expect(screen.queryByRole("dialog", { name: "applicants.mapPickerTitle" })).toBeNull();
  expect(screen.getAllByRole("dialog")).toHaveLength(1);
  expect(document.activeElement).toBe(openMapButton);
  expect(screen.getByLabelText("applicants.interviewLocation").value).toBe("Damascus Office");

  // Clicking the map overlay backdrop closes only the map without shaking the underlying form modal.
  fireEvent.click(openMapButton);
  mapDialog = screen.getByRole("dialog", { name: "applicants.mapPickerTitle" });
  fireEvent.mouseDown(mapDialog.parentElement);
  fireEvent.mouseUp(mapDialog.parentElement);
  expect(screen.queryByRole("dialog", { name: "applicants.mapPickerTitle" })).toBeNull();
  expect(screen.getAllByRole("dialog")).toHaveLength(1);
  expect(interviewDialog.getAttribute("data-shaking")).toBeNull();

  // Clicking Confirm location closes only the map and keeps the selected coordinates in the form.
  fireEvent.click(openMapButton);
  fireEvent.click(screen.getByRole("button", { name: "applicants.confirmLocation" }));
  expect(screen.queryByRole("dialog", { name: "applicants.mapPickerTitle" })).toBeNull();
  expect(screen.getAllByRole("dialog")).toHaveLength(1);
  expect(screen.getByText("33.43969, 36.26045")).toBeTruthy();
});

it("rejects Friday and Saturday from the reschedule form", () => {
  render(
    <ScheduleInterviewModal applicant={row}
      appointment={{ interview_id: 1, starts_at: "2026-12-03T11:00:00", location: "HQ" }}
      onClose={vi.fn()} update={vi.fn()} />,
  );
  const date = screen.getByLabelText("applicants.interviewDate");
  const save = screen.getByRole("button", { name: "interviews.saveReschedule" });

  for (const weekendDate of ["2026-12-04", "2026-12-05"]) {
    fireEvent.change(date, { target: { value: weekendDate } });
    fireEvent.blur(date);
    expect(screen.getByRole("alert").textContent).toBe("applicants.interviewValidation.nonWorkingDay");
    expect(save.disabled).toBe(true);
    fireEvent.submit(save.form);
  }
  expect(rescheduleInterviewApi).not.toHaveBeenCalled();
  fireEvent.change(date, { target: { value: "2026-12-06" } });
  expect(save.disabled).toBe(false);
});
