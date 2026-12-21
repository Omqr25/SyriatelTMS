import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import * as api from "../../../Api/HrApi/hrApi";
import { getDepartmentsApi } from "../../../Api/HrApi/departmentsApi";
import { getProgramsApi } from "../../../Api/HrApi/registrationApi";
import { MemoryRouter } from "react-router-dom";
import AnnouncementsPage from "./AnnouncementsPage";

vi.mock("../../../Api/HrApi/hrApi");
vi.mock("../../../Api/HrApi/departmentsApi");
vi.mock("../../../Api/HrApi/registrationApi");
vi.mock("react-toastify", () => ({ toast: { error: vi.fn(), success: vi.fn() } }));
vi.mock("react-i18next", () => {
  const t = (key) => key;
  return { useTranslation: () => ({ t, i18n: { language: "en-GB", dir: () => "ltr" } }) };
});

const announcement = {
  id: 7, title: "Schedule", description: "Meet at nine.", department_id: 1, department_name: "Engineering",
  training_program_id: 17,
  created_at: "2026-11-22T10:30:00+03:00", updated_at: "2026-11-22T10:30:00+03:00",
};

beforeEach(() => {
  vi.resetAllMocks();
  getDepartmentsApi.mockResolvedValue({ data: [{ id: 1, name: "Engineering" }] });
  getProgramsApi.mockResolvedValue({ programs: [{ id: 17, name: "First program", lifecycle_phase: "in_progress" }] });
  api.getAllAnnouncementsApi.mockResolvedValue({ data: [announcement] });
});

afterEach(cleanup);

it("publishes to exactly the selected ongoing program when several are available", async () => {
  getProgramsApi.mockResolvedValue({ programs: [
    { id: 17, name: "First program", lifecycle_phase: "in_progress" },
    { id: 19, name: "Second program", lifecycle_phase: "in_progress" },
    { id: 21, name: "Pre-training program", lifecycle_phase: "registration_closed" },
  ] });
  api.sendAnnouncementsApi.mockResolvedValue({ data: { ...announcement, id: 8, training_program_id: 19 } });
  render(<MemoryRouter><AnnouncementsPage /></MemoryRouter>);
  const create = await screen.findByRole("button", { name: "announcements.send" });
  expect(create.hasAttribute("data-floating-action")).toBe(true);
  expect(screen.queryByRole("heading", { name: "nav.announcements" })).toBeNull();
  fireEvent.click(create);
  const dialog = within(screen.getByRole("dialog"));
  const program = dialog.getByLabelText("workspace.program");
  expect(program.value).toBe("");
  expect(within(program).queryByRole("option", { name: "Pre-training program" })).toBeNull();
  fireEvent.change(program, { target: { value: "19" } });
  fireEvent.change(dialog.getByLabelText("announcements.title"), { target: { value: "New schedule" } });
  fireEvent.change(dialog.getByLabelText("announcements.details"), { target: { value: "Meet at ten." } });
  fireEvent.click(dialog.getByRole("button", { name: "announcements.send" }));
  await waitFor(() => expect(api.sendAnnouncementsApi).toHaveBeenCalledWith({
    title: "New schedule", description: "Meet at ten.", department_id: null, training_program_id: "19",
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
  expect(details.getByText(/10:30/)).toBeTruthy();
  expect(details.getByText(/11:15/)).toBeTruthy();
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

it("dims the send button and shows a message when no active program is running", async () => {
  api.getAllAnnouncementsApi.mockResolvedValue({ data: [] });
  getProgramsApi.mockResolvedValue({ programs: [
    { id: 21, name: "Pre-training program", lifecycle_phase: "registration_closed" },
  ] });
  render(<MemoryRouter><AnnouncementsPage /></MemoryRouter>);
  const send = await screen.findByRole("button", { name: "announcements.send" });
  expect(send.hasAttribute("data-floating-action")).toBe(true);
  await waitFor(() => expect(send.disabled).toBe(true));
  expect(screen.getByText("announcements.noActiveProgram")).toBeTruthy();
});

it("shows an empty-view message and enables the send button when an active program exists without announcements", async () => {
  api.getAllAnnouncementsApi.mockResolvedValue({ data: [] });
  render(<MemoryRouter><AnnouncementsPage /></MemoryRouter>);
  const send = await screen.findByRole("button", { name: "announcements.send" });
  await waitFor(() => expect(send.disabled).toBe(false));
  expect(screen.getByText("announcements.empty")).toBeTruthy();
});


it("supports keyboard and outside dismissal while keeping restricted actions off the card", async () => {
  api.getAllAnnouncementsApi.mockResolvedValue({
    data: [announcement, { ...announcement, id: 8, title: "Survey notice", survey_id: 8 }],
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
