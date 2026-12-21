import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import * as api from "../../../Api/HrApi/hrApi";
import { getDepartmentsApi } from "../../../Api/HrApi/departmentsApi";
import { getAllAnnouncementsSupervisorApi, sendAnnouncementsSupervisorApi } from "../../../Api/SupervisorApi/supervisorApi";
import SupervisorAnnouncementsPage from "../../supervisor/pages/AnnouncementsPage";
import { MemoryRouter } from "react-router-dom";
import AnnouncementsPage from "./AnnouncementsPage";

vi.mock("../../../Api/HrApi/hrApi");
vi.mock("../../../Api/HrApi/departmentsApi");
vi.mock("../../../Api/SupervisorApi/supervisorApi");
vi.mock("react-toastify", () => ({ toast: { error: vi.fn(), success: vi.fn() } }));
vi.mock("react-i18next", () => {
  const t = (key) => key;
  return { useTranslation: () => ({ t, i18n: { language: "en", dir: () => "ltr" } }) };
});

const announcement = {
  id: 7, title: "Schedule", description: "Meet at nine.", department_id: 1, department_name: "Engineering",
  training_program_id: 17,
  created_at: "2026-11-22T10:30:00+03:00", updated_at: "2026-11-22T10:30:00+03:00",
};

const sending_context = { program: { id: 17, name: "Current program" }, blocked_reason: null };

beforeEach(() => {
  vi.resetAllMocks();
  getDepartmentsApi.mockResolvedValue({ data: [{ id: 1, name: "Engineering" }] });
  api.getAllAnnouncementsApi.mockResolvedValue({ data: [announcement], sending_context });
  getAllAnnouncementsSupervisorApi.mockResolvedValue({ data: [announcement], sending_context });
});

afterEach(cleanup);

it("publishes to the only in-progress program displayed in the compose dialog", async () => {
  api.sendAnnouncementsApi.mockResolvedValue({ data: { ...announcement, id: 8 } });
  render(<MemoryRouter><AnnouncementsPage /></MemoryRouter>);
  const create = await screen.findByRole("button", { name: "announcements.send" });
  expect(create.hasAttribute("data-floating-action")).toBe(true);
  expect(screen.queryByRole("heading", { name: "nav.announcements" })).toBeNull();
  fireEvent.click(create);
  const dialog = within(screen.getByRole("dialog"));
  expect(dialog.getByText("Current program")).toBeTruthy();
  expect(dialog.queryByLabelText("workspace.program")).toBeNull();
  fireEvent.change(dialog.getByLabelText("announcements.title"), { target: { value: "New schedule" } });
  fireEvent.change(dialog.getByLabelText("announcements.details"), { target: { value: "Meet at ten." } });
  fireEvent.click(dialog.getByRole("button", { name: "announcements.send" }));
  await waitFor(() => expect(api.sendAnnouncementsApi).toHaveBeenCalledWith({
    title: "New schedule", description: "Meet at ten.", department_id: null, training_program_id: 17,
  }));
});

it("shows the supervisor the program they are sending to and pins its ID on submit", async () => {
  sendAnnouncementsSupervisorApi.mockResolvedValue({ data: { ...announcement, id: 8 } });
  render(<SupervisorAnnouncementsPage />);
  fireEvent.click(await screen.findByRole("button", { name: "announcements.send" }));
  const dialog = within(screen.getByRole("dialog"));
  expect(dialog.getByText("Current program")).toBeTruthy();
  fireEvent.change(dialog.getByLabelText("announcements.title"), { target: { value: "New schedule" } });
  fireEvent.change(dialog.getByLabelText("announcements.details"), { target: { value: "Meet at ten." } });
  fireEvent.click(dialog.getByRole("button", { name: "action.save" }));
  await waitFor(() => expect(sendAnnouncementsSupervisorApi).toHaveBeenCalledWith({
    title: "New schedule", description: "Meet at ten.", training_program_id: 17,
  }));
});

async function openActions() {
  const trigger = await screen.findByRole("button", { name: "common:label.actions" });
  fireEvent.click(trigger);
  return trigger;
}

it("shows the announcement content in a dismissible dialog", async () => {
  render(<MemoryRouter><AnnouncementsPage /></MemoryRouter>);
  const trigger = await screen.findByRole("button", { name: "announcements.open" });
  expect(screen.queryByText("Meet at nine.")).toBeNull();
  trigger.focus();
  fireEvent.click(trigger);
  const dialog = screen.getByRole("dialog", { name: "Schedule" });
  expect(within(dialog).getByText("Meet at nine.")).toBeTruthy();
  fireEvent.keyDown(dialog, { key: "Escape" });
  expect(screen.queryByRole("dialog")).toBeNull();
  expect(document.activeElement).toBe(trigger);
});

it("prefills the announcement and replaces the saved card while preserving publication time", async () => {
  api.updateAnnouncementApi.mockResolvedValue({
    data: { ...announcement, title: "Updated schedule", updated_at: "2026-11-22T11:15:00+03:00" },
  });
  render(<MemoryRouter><AnnouncementsPage /></MemoryRouter>);
  await openActions();
  fireEvent.click(screen.getByRole("menuitem", { name: "announcements.edit" }));
  const dialog = within(screen.getByRole("dialog"));
  expect(dialog.getByLabelText("announcements.title").value).toBe("Schedule");
  expect(dialog.getByLabelText("announcements.details").value).toBe("Meet at nine.");
  expect(dialog.getByLabelText("announcements.target").value).toBe("1");
  fireEvent.change(dialog.getByLabelText("announcements.title"), { target: { value: "Updated schedule" } });
  fireEvent.click(dialog.getByRole("button", { name: "announcements.saveChanges" }));
  expect(await screen.findByRole("heading", { name: "Updated schedule" })).toBeTruthy();
  expect(screen.queryByRole("heading", { name: "Schedule" })).toBeNull();
  fireEvent.click(screen.getByRole("button", { name: "announcements.open" }));
  const details = within(screen.getByRole("dialog", { name: "Updated schedule" }));
  expect(details.getByText(/^22\/11\/2026, 10:30 AM$/)).toBeTruthy();
  expect(details.getByText(/^22\/11\/2026, 11:15 AM$/)).toBeTruthy();
  expect(api.updateAnnouncementApi).toHaveBeenCalledWith(7, {
    title: "Updated schedule", description: "Meet at nine.", department_id: 1,
  });
  expect(api.getAllAnnouncementsApi).toHaveBeenCalledTimes(1);
});

it("requires confirmation for delete and removes the card only after persistence", async () => {
  api.deleteAnnouncementApi.mockResolvedValue({ data: null });
  render(<MemoryRouter><AnnouncementsPage /></MemoryRouter>);
  await openActions();
  fireEvent.click(screen.getByRole("menuitem", { name: "announcements.delete" }));
  fireEvent.click(screen.getByRole("button", { name: "common:action.cancel" }));
  expect(api.deleteAnnouncementApi).not.toHaveBeenCalled();
  await openActions();
  fireEvent.click(screen.getByRole("menuitem", { name: "announcements.delete" }));
  fireEvent.click(screen.getByRole("button", { name: "announcements.confirmDelete" }));
  await waitFor(() => expect(screen.queryByRole("heading", { name: "Schedule" })).toBeNull());
  expect(api.deleteAnnouncementApi).toHaveBeenCalledWith(7);
});

it("resolves off-page notification records and pages without refetching", async () => {
  api.getAllAnnouncementsApi.mockResolvedValue({ data: Array.from({ length: 9 }, (_, i) => ({
    ...announcement, id: i + 1, title: `Notice ${i + 1}`,
  })) });
  render(<MemoryRouter initialEntries={["/?record=9"]}><AnnouncementsPage /></MemoryRouter>);
  const dialog = await screen.findByRole("dialog", { name: "Notice 9" });
  fireEvent.keyDown(dialog, { key: "Escape" });
  await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
  expect(screen.queryByText("Notice 9")).toBeNull();
  fireEvent.click(screen.getByRole("button", { name: "2" }));
  expect(screen.getByText("Notice 9")).toBeTruthy();
  expect(api.getAllAnnouncementsApi).toHaveBeenCalledTimes(1);
});

it.each([
  ["no_active_program", true],
  ["multiple_in_progress", false],
])("disables sending in both portals when the server reports %s", async (reason, showNoActiveProgram) => {
  const response = { data: [announcement], sending_context: { program: null, blocked_reason: reason } };
  api.getAllAnnouncementsApi.mockResolvedValue(response);
  getAllAnnouncementsSupervisorApi.mockResolvedValue(response);
  render(<MemoryRouter><AnnouncementsPage /><SupervisorAnnouncementsPage /></MemoryRouter>);

  const sends = await screen.findAllByRole("button", { name: "announcements.send" });
  expect(sends).toHaveLength(2);
  expect(sends.every((send) => send.disabled && send.hasAttribute("data-floating-action"))).toBe(true);
  expect(screen.queryAllByText("announcements.noActiveProgram")).toHaveLength(showNoActiveProgram ? 2 : 0);
  expect(screen.queryByText("announcements.multipleInProgress")).toBeNull();
  expect(screen.getAllByRole("button", { name: "announcements.open" })).toHaveLength(2);
});

it("shows an empty-view message and enables the send button when an active program exists without announcements", async () => {
  api.getAllAnnouncementsApi.mockResolvedValue({ data: [], sending_context });
  render(<MemoryRouter><AnnouncementsPage /></MemoryRouter>);
  const send = await screen.findByRole("button", { name: "announcements.send" });
  await waitFor(() => expect(send.disabled).toBe(false));
  expect(screen.getByText("announcements.empty")).toBeTruthy();
});


it("supports keyboard and outside dismissal while keeping restricted actions off the card", async () => {
  api.getAllAnnouncementsApi.mockResolvedValue({
    data: [announcement, { ...announcement, id: 8, title: "Survey notice", survey_id: 8 }],
    sending_context,
  });
  render(<MemoryRouter><AnnouncementsPage /></MemoryRouter>);
  const trigger = await openActions();
  const edit = screen.getByRole("menuitem", { name: "announcements.edit" });
  expect(document.activeElement).toBe(edit);
  fireEvent.keyDown(edit, { key: "End" });
  const remove = screen.getByRole("menuitem", { name: "announcements.delete" });
  expect(document.activeElement).toBe(remove);
  fireEvent.keyDown(remove, { key: "Escape" });
  expect(document.activeElement).toBe(trigger);
  expect(screen.queryByRole("menu")).toBeNull();
  fireEvent.click(trigger);
  fireEvent.pointerDown(document.body);
  expect(screen.queryByRole("menu")).toBeNull();
  const restricted = within(screen.getByRole("heading", { name: "Survey notice" }).closest("article"));
  expect(restricted.getByRole("button", { name: "announcements.open" })).toBeTruthy();
  expect(restricted.queryByRole("button", { name: "common:label.actions" })).toBeNull();
});
