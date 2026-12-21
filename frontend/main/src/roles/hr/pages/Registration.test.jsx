import { MemoryRouter } from "react-router-dom";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import Registration from "./Registration";
import * as exportApi from "../../../Api/HrApi/applicantExportsApi";
import * as api from "../../../Api/HrApi/registrationApi";
import { toast } from "react-toastify";

vi.mock("../../../Api/HrApi/registrationApi");
vi.mock("../../../Api/HrApi/applicantExportsApi");
vi.mock("react-toastify", () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock("react-i18next", () => ({ useTranslation: () => ({ t: (key) => key, i18n: { resolvedLanguage: "en", dir: () => "ltr" } }) }));

const program = {
  id: 7, name: "Winter Training", start_date: "2030-02-01", end_date: "2030-03-31",
  application_start_date: "2030-01-01", application_end_date: "2030-01-31",
  phase: "upcoming", has_applicants: false, delete_block: null, revision: 1,
};

function openList(canArchive = false, fields = {}) {
  api.getProgramsApi.mockResolvedValue({
    can_manage: true, can_archive: canArchive, latest_start_date: "2032-12-31", programs: [{ ...program, ...fields }],
  });
  render(<MemoryRouter><Registration /></MemoryRouter>);
  return screen.findByRole("heading", { name: program.name });
}

const button = (name) => screen.getByRole("button", { name });
function action(name) {
  if (!screen.queryByRole("menu")) fireEvent.click(screen.getByRole("button", { name: "registration.programActions" }));
  return screen.getByRole("menuitem", { name });
}

beforeEach(() => vi.resetAllMocks());
afterEach(cleanup);

it("shows creation, editing, and deletion to HR without archive permission", async () => {
  await openList(false);
  expect(button("registration.add")).toBeTruthy();
  expect(within(screen.getByRole("heading", { name: program.name }).closest("section")).getByText("registration.phases.upcoming")).toBeTruthy();
  for (const date of ["1/2/30", "31/3/30", "1/1/30", "31/1/30"]) {
    expect(screen.getByText(date)).toBeTruthy();
  }
  expect(action("registration.edit").disabled).toBe(false);
  expect(action("registration.delete").disabled).toBe(false);
  expect(screen.queryByRole("menuitem", { name: "registration.archive" })).toBeNull();
});

it("creates from the existing form once and updates the list on persistence", async () => {
  await openList(false);
  fireEvent.click(button("registration.add"));
  const dialog = within(screen.getByRole("dialog"));
  expect(dialog.getAllByPlaceholderText("D/M/YY")).toHaveLength(4);
  const values = { name: "Spring", startDate: "1/2/31", endDate: "31/3/31", startDateRegistration: "1/1/31", endDateRegistration: "31/1/31" };
  for (const [label, value] of Object.entries(values)) {
    fireEvent.change(dialog.getByLabelText(`registration.${label}`), { target: { value } });
  }
  let resolve;
  api.createProgramsApi.mockImplementation(() => new Promise((done) => { resolve = done; }));
  const form = dialog.getByRole("button", { name: "registration.publishNow" }).form;
  fireEvent.submit(form);
  fireEvent.submit(form);
  expect(api.createProgramsApi).toHaveBeenCalledTimes(1);
  expect(api.createProgramsApi).toHaveBeenCalledWith({
    name: "Spring", start_date: "2031-02-01", end_date: "2031-03-31",
    application_start_date: "2031-01-01", application_end_date: "2031-01-31",
  });
  resolve([{ ...program, id: 8, name: "Spring" }, program]);
  expect(await screen.findByRole("heading", { name: "Spring" })).toBeTruthy();
});

it("saves a new program as a draft and shows it in the draft list", async () => {
  await openList(true);
  fireEvent.click(button("registration.add"));
  const dialog = within(screen.getByRole("dialog"));
  const values = {
    name: "Spring draft", startDate: "1/2/31", endDate: "31/3/31", startDateRegistration: "1/1/31", endDateRegistration: "31/1/31",
  };
  for (const [label, value] of Object.entries(values)) {
    fireEvent.change(dialog.getByLabelText(`registration.${label}`), { target: { value } });
  }
  api.createProgramsApi.mockResolvedValue([
    program, { ...program, id: 8, name: "Spring draft", phase: "archived", archived_at: "2030-01-02", delete_block: "archived" },
  ]);
  fireEvent.click(dialog.getByRole("button", { name: "registration.saveDraft" }));
  expect(await screen.findByRole("heading", { name: "Spring draft" })).toBeTruthy();
  expect(api.createProgramsApi).toHaveBeenCalledWith(expect.objectContaining({ draft: true }));
  fireEvent.click(button("searchFilter.activeFilters"));
  expect(screen.getByRole("combobox", { name: "common:label.status" }).value).toBe("archived");
  expect(action("registration.restore")).toBeTruthy();
});

it("keeps a future draft editable when its start exceeds the server's planning horizon", async () => {
  await openList();
  fireEvent.click(button("registration.add"));
  const dialog = within(screen.getByRole("dialog"));
  const values = { name: "Future draft", startDate: "1/1/33", endDate: "31/1/33", startDateRegistration: "1/1/32", endDateRegistration: "31/1/32" };
  for (const [label, value] of Object.entries(values)) {
    fireEvent.change(dialog.getByLabelText(`registration.${label}`), { target: { value } });
  }
  fireEvent.click(dialog.getByRole("button", { name: "registration.saveDraft" }));
  expect(dialog.getByRole("alert").textContent).toBe("registration.planningHorizon");
  expect(api.createProgramsApi).not.toHaveBeenCalled();

  fireEvent.change(dialog.getByLabelText("registration.startDate"), { target: { value: "31/12/32" } });
  api.createProgramsApi.mockResolvedValue([program]);
  fireEvent.click(dialog.getByRole("button", { name: "registration.saveDraft" }));
  await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
  expect(api.createProgramsApi).toHaveBeenCalledWith(expect.objectContaining({ draft: true, start_date: "2032-12-31", end_date: "2033-01-31" }));
});

it("prefills the edit form, warns for changed dates, and updates the card after confirmation", async () => {
  await openList(false, { has_applicants: true });
  api.updateProgramApi.mockResolvedValue({ ...program, start_date: "2030-02-03", revision: 2 });
  fireEvent.click(action("registration.edit"));
  const start = screen.getByLabelText("registration.startDate");
  expect(start.value).toBe("1/2/30");
  fireEvent.change(start, { target: { value: "2030-02-02" } });
  expect(button("common:action.save").disabled).toBe(true);
  fireEvent.click(screen.getByRole("checkbox"));
  fireEvent.change(start, { target: { value: "2030-02-03" } });
  expect(button("common:action.save").disabled).toBe(true);
  fireEvent.click(screen.getByRole("checkbox"));
  fireEvent.click(button("common:action.save"));
  expect(await screen.findByText("3/2/30")).toBeTruthy();
  expect(api.updateProgramApi).toHaveBeenCalledWith(7, expect.objectContaining({ expected_revision: 1, confirm_date_change: true }));
  expect(screen.queryByRole("dialog")).toBeNull();
});

it("keeps the form open when a new applicant registers during an edit", async () => {
  await openList();
  api.updateProgramApi.mockRejectedValueOnce({ response: { status: 409, data: { data: { reason: "confirm_dates" } } } });
  fireEvent.click(action("registration.edit"));
  fireEvent.change(screen.getByLabelText("registration.endDate"), { target: { value: "2030-04-30" } });
  fireEvent.click(button("common:action.save"));
  expect(await screen.findByRole("checkbox")).toBeTruthy();
  expect(screen.getByLabelText("registration.endDate").value).toBe("30/4/30");
  expect(button("common:action.save").disabled).toBe(true);
});

it("shows chronology errors and field-level server errors without discarding edits", async () => {
  await openList();
  fireEvent.click(action("registration.edit"));
  const start = screen.getByLabelText("registration.startDate");
  fireEvent.change(start, { target: { value: "2030-01-31" } });
  fireEvent.click(button("common:action.save"));
  const alert = screen.getByRole("alert");
  expect(alert.textContent).toContain("registration.trainingAfterRegistration");
  expect(alert.className).toContain("error");
  expect(start.getAttribute("aria-invalid")).toBe("true");
  expect(start.getAttribute("aria-describedby")).toBe(alert.id);
  expect(api.updateProgramApi).not.toHaveBeenCalled();
  fireEvent.change(start, { target: { value: "2030-02-04" } });
  api.updateProgramApi.mockRejectedValueOnce({ response: { status: 422, data: { errors: { name: ["Duplicate program"] } } } });
  fireEvent.click(button("common:action.save"));
  expect(await screen.findByText("Duplicate program")).toBeTruthy();
  expect(screen.getByLabelText("registration.startDate").value).toBe("4/2/30");
});

it("flags an impossible date before saving and shows shorter dates after blur", async () => {
  await openList();
  fireEvent.click(action("registration.edit"));
  const end = screen.getByLabelText("registration.endDate");
  fireEvent.change(end, { target: { value: "29/2/30" } });
  fireEvent.click(button("common:action.save"));
  expect(screen.getByRole("alert").textContent).toBe("registration.invalidDate");
  expect(api.updateProgramApi).not.toHaveBeenCalled();

  fireEvent.change(end, { target: { value: "05/03/2030" } });
  fireEvent.blur(end);
  expect(end.value).toBe("5/3/30");
  expect(screen.queryByRole("alert")).toBeNull();
});

it.each(["opened", "linked", "unknown_history"])("disables deletion with the reason %s", async (reason) => {
  await openList(false, { delete_block: reason });
  expect(action("registration.edit").disabled).toBe(false);
  expect(action("registration.delete").getAttribute("aria-disabled")).toBe("true");
  expect(screen.getByText(`registration.blocks.${reason}`)).toBeTruthy();
});

it("requires a separate delete confirmation and removes only after success", async () => {
  await openList();
  fireEvent.click(action("registration.delete"));
  fireEvent.click(button("common:action.cancel"));
  expect(api.deleteProgramApi).not.toHaveBeenCalled();
  fireEvent.click(action("registration.delete"));
  fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "registration.delete" }));
  await waitFor(() => expect(screen.queryByRole("heading", { name: program.name })).toBeNull());
  expect(api.deleteProgramApi).toHaveBeenCalledWith(7, 1);
  expect(toast.success).toHaveBeenCalledWith("registration.deleted");
});

it("searches names and filters the lifecycle or archived programs without refetching", async () => {
  api.getProgramsApi.mockResolvedValue({ can_manage: true, programs: [
    program, { ...program, id: 8, name: "Summer Training", phase: "completed" },
    { ...program, id: 9, name: "Old Training", phase: "archived", archived_at: "2028-01-03", delete_block: "archived" },
  ] });
  render(<MemoryRouter><Registration /></MemoryRouter>);
  await screen.findByRole("heading", { name: program.name });
  const search = screen.getByRole("searchbox");
  fireEvent.change(search, { target: { value: " SUMMER " } });
  expect(screen.getByRole("heading", { name: program.name })).toBeTruthy();
  await waitFor(() => expect(screen.queryByRole("heading", { name: program.name })).toBeNull());
  expect(screen.getByRole("heading", { name: "Summer Training" })).toBeTruthy();
  fireEvent.click(button("searchFilter.filters"));
  expect(screen.queryByRole("heading", { name: program.name })).toBeNull();
  fireEvent.change(screen.getByRole("combobox", { name: "common:label.status" }), { target: { value: "upcoming" } });
  expect(screen.getByRole("status").textContent).toContain("registration.noMatches");
  fireEvent.change(search, { target: { value: "" } });
  fireEvent.change(screen.getByRole("combobox", { name: "common:label.status" }), { target: { value: "archived" } });
  await screen.findByRole("heading", { name: "Old Training" });
  expect(action("registration.delete").getAttribute("aria-disabled")).toBe("true");
  expect(api.getProgramsApi).toHaveBeenCalledTimes(1);
});

it("archives and restores the card through separate confirmations", async () => {
  await openList(true);
  const archived = { ...program, archived_at: "2030-01-02", delete_block: "archived", phase: "archived", revision: 2 };
  api.setProgramArchivedApi.mockResolvedValueOnce(archived).mockResolvedValueOnce({ ...program, revision: 3 });
  fireEvent.click(action("registration.archive"));
  expect(api.setProgramArchivedApi).not.toHaveBeenCalled();
  fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "registration.archive" }));
  await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
  expect(api.setProgramArchivedApi).toHaveBeenCalledWith(7, true, 1);
  fireEvent.click(await screen.findByRole("button", { name: "searchFilter.activeFilters" }));
  expect(screen.getByRole("combobox", { name: "common:label.status" }).value).toBe("archived");
  fireEvent.click(action("registration.restore"));
  fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "registration.restore" }));
  await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
  expect(api.setProgramArchivedApi).toHaveBeenCalledWith(7, false, 2);
  await waitFor(() => expect(screen.getByRole("combobox", { name: "common:label.status" }).value).toBe("current"));
  expect(screen.getByRole("heading", { name: program.name })).toBeTruthy();
});

it("saves ordered choice questions and publishes the persisted revision", async () => {
  const draft = { form: null, revision: 0, published_at: null, can_edit: true, requires_history_confirmation: true };
  const question = { id: 25, prompt: "Preferred area", type: "multiple_choice", required: true, min_value: null, max_value: null };
  const saved = { ...draft, revision: 1, form: { id: 8, questions: [{
    ...question, options: [{ id: 4, label: "Operations" }, { id: 3, label: "Support" }],
  }] } };
  api.getApplicationForm.mockResolvedValue(draft);
  api.saveApplicationForm.mockResolvedValue(saved);
  api.publishApplicationForm.mockResolvedValue({ ...saved, can_edit: false, published_at: "2030-01-01T00:00:00Z" });

  await openList();
  fireEvent.click(action("applicationForm.manage"));
  const dialog = within(screen.getByRole("dialog"));
  fireEvent.click(await dialog.findByRole("button", { name: "applicationForm.addQuestion" }));
  fireEvent.change(dialog.getByLabelText("applicationForm.prompt"), { target: { value: question.prompt } });
  fireEvent.change(dialog.getByLabelText("applicationForm.type"), { target: { value: question.type } });
  fireEvent.click(dialog.getByLabelText("applicationForm.required"));
  fireEvent.click(dialog.getByRole("button", { name: "applicationForm.addOption" }));
  fireEvent.click(dialog.getByRole("button", { name: "applicationForm.addOption" }));
  const optionInputs = dialog.getAllByRole("textbox", { name: "applicationForm.option" });
  fireEvent.change(optionInputs[0], { target: { value: "Support" } });
  fireEvent.change(optionInputs[1], { target: { value: "Operations" } });
  fireEvent.click(dialog.getAllByRole("button", { name: "applicationForm.moveUp" })[1]);

  expect(dialog.getByRole("button", { name: "applicationForm.publish" }).disabled).toBe(true);
  fireEvent.click(dialog.getByRole("button", { name: "applicationForm.saveDraft" }));
  await waitFor(() => expect(api.saveApplicationForm).toHaveBeenCalledWith(7, {
    expected_revision: 0,
    questions: [{
      prompt: question.prompt, type: question.type, required: true,
      min_value: null, max_value: null, options: ["Operations", "Support"],
    }],
  }, "en"));
  await waitFor(() => expect(dialog.getByRole("button", { name: "applicationForm.publish" }).disabled).toBe(false));
  fireEvent.click(dialog.getByRole("button", { name: "applicationForm.publish" }));
  const confirm = dialog.getByRole("button", { name: "applicationForm.confirmButton" });
  expect(confirm.disabled).toBe(true);
  fireEvent.click(dialog.getByLabelText("applicationForm.confirmUnopened"));
  fireEvent.click(confirm);
  await waitFor(() => expect(api.publishApplicationForm).toHaveBeenCalledWith(7, {
    expected_revision: 1, confirm_unopened: true,
  }, "en"));
  await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
});


it("reopens the selected program’s persisted export and downloads the ready part independently", async () => {
  const snapshot = {
    id: "snapshot-7", applicant_count: 3, capture_state: "ready", excel_state: "none",
    documents_state: "ready", document_warnings: 1, operation: null,
    created_at: "2030-01-01T12:00:00+03:00", expires_at: "2030-01-02T12:00:00+03:00",
    tasks: [{ id: 53, kind: "zip", part: 1, state: "ready", bytes: 90000 }],
  };
  exportApi.listApplicantExports.mockResolvedValue({ data: [snapshot], retention_hours: 24 });
  await openList();
  fireEvent.click(action("applicantExports.open"));
  expect(await screen.findByRole("button", { name: "download" })).toBeTruthy();
  expect(exportApi.listApplicantExports).toHaveBeenCalledWith(7, expect.any(AbortSignal), undefined);
  fireEvent.click(button("download"));
  expect(exportApi.downloadApplicantArtifact).toHaveBeenCalledWith("snapshot-7", 53);
  fireEvent.click(button("action.close"));
  fireEvent.click(action("applicantExports.open"));
  expect(await screen.findByRole("button", { name: "download" })).toBeTruthy();
  exportApi.requestApplicantExport.mockResolvedValue("snapshot-7");
  fireEvent.click(button("excel"));
  await waitFor(() => expect(exportApi.requestApplicantExport).toHaveBeenCalledWith(
    7, { kind: "excel", fresh: false, snapshot_id: "snapshot-7" }, "en",
  ));
});

it("keeps card information in place and restores focus when the action menu closes", async () => {
  const heading = await openList(true, { delete_block: "linked" });
  const card = within(heading.closest("section"));
  const link = card.getByRole("link", { name: program.name });
  expect(link.getAttribute("href")).toBe("/hr/dashboard?tab=analytics&training_program_id=7");
  expect(link.contains(heading)).toBe(true);
  expect(within(link).getAllByText(/1\/2\/30|31\/3\/30|1\/1\/30|31\/1\/30/)).toHaveLength(4);
  expect(card.getAllByRole("link")).toHaveLength(1);
  expect(card.getAllByRole("button")).toHaveLength(1);
  const trigger = card.getByRole("button", { name: "registration.programActions" });
  expect(link.contains(trigger)).toBe(false);
  trigger.focus();
  fireEvent.keyDown(trigger, { key: "ArrowDown" });
  const items = card.getAllByRole("menuitem");
  expect(items).toHaveLength(5);
  expect(document.activeElement).toBe(items[0]);
  fireEvent.keyDown(items[0], { key: "End" });
  expect(document.activeElement).toBe(items[4]);
  expect(items[4].getAttribute("aria-disabled")).toBe("true");
  fireEvent.keyDown(items[4], { key: "Escape" });
  expect(card.queryByRole("menu")).toBeNull();
  expect(document.activeElement).toBe(trigger);
});

it("loads retained history and keeps a ready workbook available with a failed document stage", async () => {
  const base = { applicant_count: 4, capture_state: "failed", documents_state: "failed", document_warnings: null,
    data_state: "ready", excel_state: "ready", expires_at: "2030-01-03T12:00:00+03:00",
    created_at: "2030-01-02T12:00:00+03:00", tasks: [{ id: 21, kind: "excel", state: "ready" }] };
  exportApi.listApplicantExports.mockImplementation(async (_, _signal, options) => options?.before
    ? { data: [{ ...base, id: "former-export" }], next_before: null }
    : { data: [{ ...base, id: "current-export" }], next_before: "current-export", retention_hours: 24 });
  await openList();
  fireEvent.click(action("applicantExports.open"));
  expect(await screen.findByText("unavailableCount")).toBeTruthy();
  expect(button("downloadExcel")).toBeTruthy();
  expect(button("retry.documents")).toBeTruthy();
  expect(screen.queryByRole("button", { name: "refresh" })).toBeNull();
  fireEvent.click(button("older"));
  await waitFor(() => expect(screen.getAllByRole("option").some((option) => option.value === "former-export")).toBe(true));
  fireEvent.change(screen.getByLabelText("previous"), { target: { value: "former-export" } });
  fireEvent.click(button("downloadExcel"));
  expect(exportApi.downloadApplicantArtifact).toHaveBeenCalledWith("former-export", 21);
});

it("polls while the modal is idle, speeds up on active work, and stops on close", async () => {
  await openList();
  const data = { id: "polling-export", capture_state: "queued", data_state: "ready", excel_state: "queued",
    documents_state: "none", applicant_count: 2, document_warnings: null, tasks: [],
    created_at: "2030-01-01T12:00:00+03:00", expires_at: "2030-01-02T12:00:00+03:00" };
  exportApi.listApplicantExports.mockResolvedValueOnce({ data: [], retention_hours: 24 })
    .mockResolvedValue({ data: [data], retention_hours: 24 });
  vi.useFakeTimers();
  try {
    const exportAction = action("applicantExports.open");
    await act(async () => { fireEvent.click(exportAction); });
    expect(exportApi.listApplicantExports).toHaveBeenCalledTimes(1);
    await act(async () => { await vi.advanceTimersByTimeAsync(20000); });
    expect(exportApi.listApplicantExports).toHaveBeenCalledTimes(2);
    await act(async () => { await vi.advanceTimersByTimeAsync(4000); });
    expect(exportApi.listApplicantExports).toHaveBeenCalledTimes(3);
    fireEvent.click(button("action.close"));
    await act(async () => { await vi.advanceTimersByTimeAsync(20000); });
    expect(exportApi.listApplicantExports).toHaveBeenCalledTimes(3);
  } finally {
    vi.useRealTimers();
  }
});

it.each([
  ["upcoming", {}, false],
  ["archived", { is_draft: true, archived_at: "2030-01-02" }, false],
  ["completed", {}, true],
  ["archived", { administratively_archived_at: "2030-01-02", archived_at: "2030-01-02" }, true],
])("offers historical records only for completed or administratively archived programs (%s)", async (phase, fields, available) => {
  api.getProgramsApi.mockResolvedValue({ can_manage: true, can_archive: true, programs: [{ ...program, phase, ...fields }] });
  render(<MemoryRouter><Registration /></MemoryRouter>);
  if (fields.archived_at) {
    fireEvent.click(await screen.findByRole("button", { name: "searchFilter.filters" }));
    fireEvent.change(screen.getByRole("combobox", { name: "common:label.status" }), { target: { value: "archived" } });
  }
  expect((await screen.findByRole("link", { name: program.name })).getAttribute("href"))
    .toBe("/hr/dashboard?tab=analytics&training_program_id=7");
  fireEvent.click(button("registration.programActions"));
  const history = screen.queryByRole("menuitem", { name: "historicalRecords.title" });
  expect(Boolean(history)).toBe(available);
  if (available) {
    fireEvent.click(history);
    expect(screen.queryByRole("menu")).toBeNull();
  }
});

it("restores a program page and resets it when searching across the full list", async () => {
  const programs = Array.from({ length: 7 }, (_, i) => ({ ...program, id: i + 1, name: `Cohort ${i + 1}` }));
  api.getProgramsApi.mockResolvedValue({ programs });
  render(<MemoryRouter initialEntries={["/?page=2"]}><Registration /></MemoryRouter>);
  await screen.findByRole("heading", { name: "Cohort 7" });
  expect(screen.queryByText("Cohort 1")).toBeNull();
  fireEvent.change(screen.getByRole("searchbox"), { target: { value: "Cohort 1" } });
  await waitFor(() => expect(screen.queryByRole("navigation")).toBeNull());
  expect(screen.getByText("Cohort 1")).toBeTruthy();
  fireEvent.change(screen.getByRole("searchbox"), { target: { value: "" } });
  await screen.findByRole("navigation");
  expect(screen.getByText("Cohort 6")).toBeTruthy();
  expect(screen.queryByText("Cohort 7")).toBeNull();
  expect(api.getProgramsApi).toHaveBeenCalledTimes(1);
});

it("marks overflowing program names for marquee while keeping one accessible heading name", async () => {
  const longName = "Very Long Training Program Name For Seamless Marquee Overflow Behavior";
  const originalClientWidth = Object.getOwnPropertyDescriptor(HTMLElement.prototype, "clientWidth");
  const originalScrollWidth = Object.getOwnPropertyDescriptor(HTMLElement.prototype, "scrollWidth");
  Object.defineProperty(HTMLElement.prototype, "clientWidth", { configurable: true, get() { return this.tagName === "DIV" ? 180 : 0; } });
  Object.defineProperty(HTMLElement.prototype, "scrollWidth", { configurable: true, get() { return this.tagName === "H3" ? 420 : 0; } });

  try {
    api.getProgramsApi.mockResolvedValue({
      can_manage: true, can_archive: false, latest_start_date: "2032-12-31", programs: [{ ...program, name: longName }],
    });
    render(<MemoryRouter><Registration /></MemoryRouter>);
    const heading = await screen.findByRole("heading", { name: longName });
    const viewport = heading.parentElement;
    expect(viewport.getAttribute("data-overflowing")).toBe("true");
    expect(heading.style.getPropertyValue("--marquee-shift")).toBe("-50%");
    expect(heading.querySelectorAll("[aria-hidden='true']")).toHaveLength(1);
  } finally {
    if (originalClientWidth) Object.defineProperty(HTMLElement.prototype, "clientWidth", originalClientWidth);
    else delete HTMLElement.prototype.clientWidth;
    if (originalScrollWidth) Object.defineProperty(HTMLElement.prototype, "scrollWidth", originalScrollWidth);
    else delete HTMLElement.prototype.scrollWidth;
  }
});

it("lets HR view and copy application questions from completed or archived programs into a new program", async () => {
  sessionStorage.clear();
  const completed = { ...program, id: 8, name: "Completed Cohort", phase: "completed" };
  const archived = { ...program, id: 9, name: "Archived Cohort", phase: "archived", archived_at: "2030-01-02" };
  const completedQuestion = {
    id: 51, prompt: "Preferred track", type: "single_choice", required: true,
    min_value: null, max_value: null, options: [{ id: 11, label: "Networks" }, { id: 12, label: "Cloud" }],
  };
  const archivedQuestion = {
    id: 52, prompt: "Years of experience", type: "number", required: false,
    min_value: "0", max_value: "10", options: [],
  };

  api.getProgramsApi.mockResolvedValue({ can_manage: true, can_archive: true, programs: [program, completed, archived] });
  api.getApplicationForm.mockImplementation(async (id) => {
    if (id === 8) return { form: { id: 18, questions: [completedQuestion] }, revision: 1, published_at: "2029-12-01T00:00:00Z", can_edit: false };
    if (id === 9) return { form: { id: 19, questions: [archivedQuestion] }, revision: 1, published_at: "2028-12-01T00:00:00Z", can_edit: false };
    return { form: null, revision: 0, published_at: null, can_edit: true, requires_history_confirmation: false };
  });
  api.saveApplicationForm.mockResolvedValue({
    form: { id: 20, questions: [archivedQuestion, completedQuestion] },
    revision: 1, published_at: null, can_edit: true, requires_history_confirmation: false,
  });

  render(<MemoryRouter><Registration /></MemoryRouter>);
  const completedCard = within((await screen.findByRole("heading", { name: "Completed Cohort" })).closest("section"));
  fireEvent.click(completedCard.getByRole("button", { name: "registration.programActions" }));
  fireEvent.click(completedCard.getByRole("menuitem", { name: "applicationForm.manage" }));

  const readOnlyDialog = within(screen.getByRole("dialog"));
  expect(await readOnlyDialog.findByText("Preferred track")).toBeTruthy();
  expect(readOnlyDialog.getByText("Networks")).toBeTruthy();
  fireEvent.click(readOnlyDialog.getByRole("button", { name: "applicationForm.copyAll" }));
  expect(toast.success).toHaveBeenCalledWith("applicationForm.copiedAll");
  fireEvent.click(readOnlyDialog.getByRole("button", { name: "action.close" }));

  const upcomingCard = within(screen.getByRole("heading", { name: program.name }).closest("section"));
  fireEvent.click(upcomingCard.getByRole("button", { name: "registration.programActions" }));
  fireEvent.click(upcomingCard.getByRole("menuitem", { name: "applicationForm.manage" }));

  const editorDialog = within(screen.getByRole("dialog"));
  fireEvent.click(await editorDialog.findByRole("button", { name: "applicationForm.copyFromProgram" }));
  fireEvent.change(editorDialog.getByLabelText("applicationForm.sourceProgram"), { target: { value: "9" } });
  expect(await editorDialog.findByText("Years of experience")).toBeTruthy();
  fireEvent.click(editorDialog.getByRole("button", { name: "applicationForm.copyAllToForm" }));
  fireEvent.click(editorDialog.getByRole("button", { name: "applicationForm.pasteCopied" }));

  expect(editorDialog.getByDisplayValue("Years of experience")).toBeTruthy();
  expect(editorDialog.getByDisplayValue("Preferred track")).toBeTruthy();
  fireEvent.click(editorDialog.getByRole("button", { name: "applicationForm.saveDraft" }));
  await waitFor(() => expect(api.saveApplicationForm).toHaveBeenCalledWith(7, {
    expected_revision: 0,
    questions: [
      { prompt: "Years of experience", type: "number", required: false, min_value: "0", max_value: "10", options: [] },
      { prompt: "Preferred track", type: "single_choice", required: true, min_value: null, max_value: null, options: ["Networks", "Cloud"] },
    ],
  }, "en"));
});

it("keeps training in progress first while sorting the other cards by training start date", async () => {
  api.getProgramsApi.mockResolvedValue({ programs: [
    { ...program, id: 1, name: "Completed program", phase: "completed", start_date: "2028-10-01" },
    { ...program, id: 2, name: "Upcoming program", start_date: "2030-04-01" },
    { ...program, id: 3, name: "Ongoing program", phase: "in_progress", start_date: "2029-01-01" },
  ] });
  render(<MemoryRouter><Registration /></MemoryRouter>);
  await screen.findByRole("heading", { name: "Ongoing program" });
  const names = () => screen.getAllByRole("heading").map((heading) => heading.textContent);
  expect(names()).toEqual(["Ongoing program", "Upcoming program", "Completed program"]);

  fireEvent.click(button("searchFilter.filters"));
  fireEvent.change(screen.getByRole("combobox", { name: "registration.sortByStartDate" }), {
    target: { value: "oldest" },
  });
  expect(names()).toEqual(["Ongoing program", "Completed program", "Upcoming program"]);

  fireEvent.change(screen.getByRole("combobox", { name: "common:label.status" }), {
    target: { value: "completed" },
  });
  expect(names()).toEqual(["Completed program"]);
});
