import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import i18n from "../../i18n";
import DepartmentsPage from "../../roles/hr/pages/DepartmentsPage";
import ScheduleInterviewModal from "../../roles/hr/components/ScheduleInterviewModal";
import TaskFeedbackModal from "../../roles/supervisor/components/TaskFeedbackModal";
import EvaluationPage from "../../roles/trainee/pages/evaluation/EvaluationPage";
import GalleryPage from "../../roles/hr/pages/GalleryPage";
import ApplicationFormEditor from "../../roles/hr/components/ApplicationFormEditor";
import CreateProgramModal from "../../roles/supervisor/components/createProgramModel";
import useDepartments from "../../hooks/HrHooks/useDepartments";
import { createInterviewApi } from "../../Api/HrApi/interviewApi";
import { getTraineeEvaluation, requestReEvaluation } from "../../Api/Trainee/evaluationApi";
import { deleteGalleryPhoto, getGalleryPage, saveGalleryPhoto } from "../../Api/galleryApi";
import { getApplicationForm, saveApplicationForm } from "../../Api/HrApi/registrationApi";
import { createProgramApi } from "../../Api/SupervisorApi/supervisorApi";

vi.mock("../../hooks/HrHooks/useDepartments");
vi.mock("../../Api/HrApi/interviewApi", () => ({
  createInterviewApi: vi.fn(),
}));
vi.mock("../../Api/Trainee/evaluationApi", () => ({
  getTraineeEvaluation: vi.fn(),
  requestReEvaluation: vi.fn(),
}));
vi.mock("../../Api/galleryApi", () => ({
  getGalleryPage: vi.fn(),
  saveGalleryPhoto: vi.fn(),
  deleteGalleryPhoto: vi.fn(),
  galleryImageUrl: (photo) => `/gallery/${photo.id}.jpg`,
}));
vi.mock("../../Api/HrApi/registrationApi", () => ({
  getApplicationForm: vi.fn(),
  saveApplicationForm: vi.fn(),
  publishApplicationForm: vi.fn(),
}));
vi.mock("../../Api/SupervisorApi/supervisorApi", () => ({
  createProgramApi: vi.fn(),
  updateProgramApi: vi.fn(),
  createTaskApi: vi.fn(),
  updateTaskApi: vi.fn(),
  getTaskCandidatesApi: vi.fn().mockResolvedValue({ data: [] }),
}));
vi.mock("react-toastify", () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

beforeEach(async () => {
  vi.clearAllMocks();
  await i18n.changeLanguage("en");
});

afterEach(() => {
  cleanup();
});

const fireUnload = () => {
  const event = new Event("beforeunload", { cancelable: true });
  window.dispatchEvent(event);
  return event.defaultPrevented;
};

describe("Refactored modal forms close guard integration", () => {
  it("guards DepartmentsPage add modal across dirty Escape, backdrop shake, and submit", async () => {
    const createDepartments = vi.fn().mockResolvedValue({ message: "Created" });
    useDepartments.mockReturnValue({
      Departments: [],
      loading: false,
      loadingCreate: false,
      createDepartments,
      refreshing: false,
    });

    render(<MemoryRouter><DepartmentsPage /></MemoryRouter>);
    fireEvent.click(screen.getByRole("button", { name: "Add department" }));

    // Untouched closes immediately
    fireEvent.keyDown(document, { key: "Escape" });
    expect(screen.queryByRole("dialog")).toBeNull();

    fireEvent.click(screen.getByRole("button", { name: "Add department" }));
    fireEvent.change(screen.getByLabelText("Department name"), { target: { value: "Cloud" } });
    fireEvent.change(screen.getByLabelText("Department location"), { target: { value: "Damascus" } });
    expect(fireUnload()).toBe(true);

    // Backdrop click shakes without closing or opening confirmation
    const dialog = screen.getByRole("dialog", { name: "Add department" });
    const overlay = dialog.parentElement;
    fireEvent.mouseDown(overlay);
    fireEvent.mouseUp(overlay);
    expect(dialog.getAttribute("data-shaking")).toBe("true");
    expect(screen.queryByRole("dialog", { name: "Discard unsaved changes?" })).toBeNull();

    // Explicit close prompts and Keep Editing keeps values
    fireEvent.keyDown(document, { key: "Escape" });
    fireEvent.click(screen.getByRole("button", { name: "Keep Editing" }));
    expect(screen.getByLabelText("Department name").value).toBe("Cloud");

    // Submit bypasses close guard and removes beforeunload
    fireEvent.click(screen.getByRole("button", { name: "Save" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(createDepartments).toHaveBeenCalledTimes(1);
    expect(fireUnload()).toBe(false);
  });

  it("treats ScheduleInterviewModal prefilled default location as clean and guards edits", async () => {
    const onClose = vi.fn();
    createInterviewApi.mockResolvedValue({ message: "Scheduled" });
    const applicant = { id: 12, full_name: "Lina", supervisors: [{ id: 5, name: "Tariq" }] };

    const { rerender } = render(
      <ScheduleInterviewModal applicant={applicant} onClose={onClose} />,
    );
    expect(fireUnload()).toBe(false);

    // Clean modal closes immediately on X
    fireEvent.click(screen.getByRole("button", { name: "Close" }));
    expect(onClose).toHaveBeenCalledTimes(1);

    rerender(<ScheduleInterviewModal key="second" applicant={applicant} onClose={onClose} />);
    fireEvent.change(screen.getByLabelText("Location"), { target: { value: "Branch 2" } });
    expect(fireUnload()).toBe(true);

    fireEvent.click(screen.getByRole("button", { name: "Close" }));
    expect(screen.getByRole("dialog", { name: "Discard unsaved changes?" })).toBeTruthy();
    fireEvent.click(screen.getByRole("button", { name: "Discard" }));
    expect(onClose).toHaveBeenCalledTimes(2);
    expect(fireUnload()).toBe(false);
  });

  it("guards TaskFeedbackModal Cancel button and submits cleanly", async () => {
    const onClose = vi.fn();
    const onSubmit = vi.fn().mockResolvedValue(true);
    render(<TaskFeedbackModal action="evaluate" onClose={onClose} onSubmit={onSubmit} />);

    fireEvent.change(screen.getByLabelText("Feedback"), { target: { value: "Great work" } });
    fireEvent.click(screen.getByRole("button", { name: "Cancel" }));
    expect(screen.getByRole("dialog", { name: "Discard unsaved changes?" })).toBeTruthy();

    fireEvent.click(screen.getByRole("button", { name: "Keep Editing" }));
    expect(screen.getByLabelText("Feedback").value).toBe("Great work");

    fireEvent.click(screen.getByRole("button", { name: "Confirm Evaluation" }));
    await waitFor(() => expect(onSubmit).toHaveBeenCalledWith("Great work"));
    expect(fireUnload()).toBe(false);
  });

  it("guards Trainee EvaluationPage re-evaluation modal and resets reason on Discard", async () => {
    getTraineeEvaluation.mockResolvedValue({
      data: {
        evaluation: { overall_rating: "4.00", score: "80.00", potential_for_hiring: true, indicators: [] },
        can_request_reevaluation: true,
      },
    });
    requestReEvaluation.mockResolvedValue({ message: "Sent" });

    render(
      <MemoryRouter>
        <EvaluationPage />
      </MemoryRouter>,
    );

    fireEvent.click(await screen.findByRole("button", { name: "Re-Evaluate" }));
    fireEvent.change(screen.getByLabelText("Reason"), { target: { value: "Please recheck my attendance score." } });
    expect(fireUnload()).toBe(true);

    fireEvent.keyDown(document, { key: "Escape" });
    fireEvent.click(screen.getByRole("button", { name: "Discard" }));
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(fireUnload()).toBe(false);

    // Reopening starts blank
    fireEvent.click(screen.getByRole("button", { name: "Re-Evaluate" }));
    expect(screen.getByLabelText("Reason").value).toBe("");
  });

  it("upgrades GalleryPage PhotoEditor to GuardedFormModal with backdrop shake and discard confirmation", async () => {
    getGalleryPage.mockResolvedValue({
      current_page: 1,
      last_page: 1,
      data: [{ id: 1, title: "Orientation", description: "Day 1", image_version: "v1" }],
    });
    saveGalleryPhoto.mockResolvedValue({});
    deleteGalleryPhoto.mockResolvedValue({});

    render(<GalleryPage />);
    fireEvent.click(await screen.findByRole("button", { name: "Edit Orientation" }));

    const picker = screen.getByLabelText("Replace photo (optional)", { selector: "input" });
    expect(picker.hidden).toBe(true);
    const openPicker = vi.spyOn(picker, "click");
    fireEvent.click(screen.getByRole("button", { name: "Browse files" }));
    expect(openPicker).toHaveBeenCalledOnce();

    const titleInput = screen.getByLabelText("Title");
    fireEvent.change(titleInput, { target: { value: "Orientation Updated" } });

    const dialog = screen.getByRole("dialog", { name: "Edit photo" });
    const overlay = dialog.parentElement;
    fireEvent.mouseDown(overlay);
    fireEvent.mouseUp(overlay);
    expect(dialog.getAttribute("data-shaking")).toBe("true");

    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    expect(screen.getByRole("dialog", { name: "Discard unsaved changes?" })).toBeTruthy();
    fireEvent.click(screen.getByRole("button", { name: "Discard" }));
    expect(screen.queryByRole("dialog")).toBeNull();

    // Delete confirmation modal is not dirty and closes immediately on backdrop click
    fireEvent.click(screen.getByRole("button", { name: "Delete Orientation" }));
    const deleteOverlay = screen.getByRole("dialog", { name: "Delete photo" }).parentElement;
    fireEvent.mouseDown(deleteOverlay);
    fireEvent.mouseUp(deleteOverlay);
    expect(screen.queryByRole("dialog")).toBeNull();
  });

  it("guards ApplicationFormEditor until draft is saved", async () => {
    const onClose = vi.fn();
    getApplicationForm.mockResolvedValue({
      form: { questions: [] },
      revision: 0,
      can_edit: true,
    });
    saveApplicationForm.mockResolvedValue({
      form: {
        questions: [{ id: 1, type: "text", prompt: "Why Syriatel?", required: false, min_value: null, max_value: null, options: [] }],
      },
      revision: 1,
      can_edit: true,
    });

    render(<ApplicationFormEditor program={{ id: 7, name: "Summer" }} onClose={onClose} onPublished={vi.fn()} />);
    fireEvent.click(await screen.findByRole("button", { name: "Add question" }));
    fireEvent.change(screen.getByLabelText("Prompt"), { target: { value: "Why Syriatel?" } });
    expect(fireUnload()).toBe(true);

    fireEvent.keyDown(document, { key: "Escape" });
    expect(screen.getByRole("dialog", { name: "Discard unsaved changes?" })).toBeTruthy();
    fireEvent.click(screen.getByRole("button", { name: "Keep Editing" }));

    fireEvent.click(screen.getByRole("button", { name: "Save question draft" }));
    await waitFor(() => expect(saveApplicationForm).toHaveBeenCalledTimes(1));
    expect(fireUnload()).toBe(false);

    // Once saved, closing is immediate
    fireEvent.keyDown(document, { key: "Escape" });
    expect(onClose).toHaveBeenCalledTimes(1);
  });

  it("guards CreateProgramModal and nested CreateTaskModal independently", async () => {
    const onClose = vi.fn();
    createProgramApi.mockResolvedValue({ message: "Created", data: { id: 99 } });

    render(<CreateProgramModal onClose={onClose} onSuccess={vi.fn()} />);

    // Open nested task modal
    fireEvent.click(screen.getByRole("button", { name: "Add Task" }));
    const taskDialog = screen.getByRole("dialog", { name: "Create New Task" });
    expect(within(taskDialog).getByLabelText("Instructions").maxLength).toBe(2000);
    fireEvent.change(within(taskDialog).getByLabelText("Task Name"), { target: { value: "Setup Repo" } });
    fireEvent.change(within(taskDialog).getByLabelText("Deadline"), { target: { value: "2030-05-01T10:00" } });

    // Cancel inside nested task modal triggers discard confirm for task
    fireEvent.click(within(taskDialog).getByRole("button", { name: "Cancel" }));
    expect(screen.getByRole("dialog", { name: "Discard unsaved changes?" })).toBeTruthy();
    fireEvent.click(screen.getByRole("button", { name: "Keep Editing" }));

    // Staging task closes nested modal immediately and makes program modal dirty
    const saveTaskBtn = within(taskDialog).getByRole("button", { name: "Save draft" });
    await waitFor(() => expect(saveTaskBtn.disabled).toBe(false));
    fireEvent.click(saveTaskBtn);
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Create New Task" })).toBeNull());
    expect(screen.getByText(/Setup Repo/)).toBeTruthy();
    expect(fireUnload()).toBe(true);

    // Explicit close on program modal now asks before discarding staged task
    fireEvent.click(screen.getByRole("button", { name: "Cancel" }));
    expect(screen.getByRole("dialog", { name: "Discard unsaved changes?" })).toBeTruthy();
    fireEvent.click(screen.getByRole("button", { name: "Discard" }));
    expect(onClose).toHaveBeenCalledTimes(1);
    expect(fireUnload()).toBe(false);
  });
});
