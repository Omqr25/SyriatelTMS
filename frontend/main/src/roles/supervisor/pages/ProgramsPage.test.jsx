import { afterEach, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { MemoryRouter, Route, Routes } from "react-router-dom";
import i18n from "../../../i18n";
import { getMyProgramApi, getProgramApi, getTaskCandidatesApi, reviewPlanDatesApi } from "../../../Api/SupervisorApi/supervisorApi";
import MilestoneWorkspace from "./MilestoneWorkspace";
import ProgramsPage from "./ProgramsPage";

vi.mock("../../../Api/SupervisorApi/supervisorApi", () => ({
  getMyProgramApi: vi.fn(),
  getProgramApi: vi.fn(),
  getTaskCandidatesApi: vi.fn(),
  reviewPlanDatesApi: vi.fn(),
}));

afterEach(() => {
  cleanup();
  vi.resetAllMocks();
});

const training = { id: 7, name: "HR cycle", start_date: "2026-04-01", end_date: "2026-05-10" };
const plan = {
  id: 1, title: "Current plan", can_update: true,
  phases: [{ id: 8, name: "Practice", tasks: [
    { trainee: { id: 3 }, status: "completed" }, { status: "draft" },
  ] }],
};
const review = {
  revision: 2, previous_start: training.start_date, previous_end: "2026-05-01",
  new_start: training.start_date, new_end: training.end_date,
};

function openPage() {
  render(<MemoryRouter initialEntries={["/supervisor/programs?program=99"]}><ProgramsPage /></MemoryRouter>);
}

it.each(["ar", "en"])("shows a localized empty state and a manual, dateless create form in %s", async lang => {
  await i18n.changeLanguage(lang);
  getMyProgramApi.mockResolvedValueOnce({ training: null, data: [] })
    .mockResolvedValue({ training, reviews: [], data: [], can_create: true });
  openPage();
  await screen.findByText(lang === "ar" ? "لا يوجد برنامج تدريبي نشط حالياً" : "There is currently no active training program.");
  expect(screen.queryByRole("button")).toBeNull();
  fireEvent.focus(window);
  fireEvent.click(await screen.findByRole("button", { name: i18n.t("milestoneWorkspace:createPlan") }));
  await screen.findByRole("dialog");
  expect(document.querySelectorAll("time")).toHaveLength(2);
  expect(document.querySelector("input[type=date], select, details")).toBeNull();
});

it("reuses the current plan and acknowledges only the displayed revision", async () => {
  await i18n.changeLanguage("en");
  const workspace = { training, reviews: [review], data: [plan], can_create: false };
  getMyProgramApi.mockResolvedValueOnce(workspace)
    .mockResolvedValue({ ...workspace, reviews: [{ ...review, revision: 3, previous_end: "2026-04-12" }] });
  openPage();
  await screen.findByText(plan.title);
  expect(screen.queryByText("Create Training Program")).toBeNull();
  expect(screen.getByRole("progressbar").value).toBe(100);
  expect(screen.getByRole("link").getAttribute("href")).toBe("/supervisor/programs/1/milestones/8");
  expect(document.querySelector("select, details")).toBeNull();
  fireEvent.click(screen.getByText("Reviewed"));
  expect(reviewPlanDatesApi).toHaveBeenCalledWith(1, 2);
  await waitFor(() => expect(screen.getByText(/Apr 12, 2026/)).toBeTruthy());
  expect(screen.getByText("Reviewed")).toBeTruthy();
});

it("returns stale milestone links to the current workspace without loading trainees", async () => {
  await i18n.changeLanguage("en");
  getProgramApi.mockRejectedValue({ response: { status: 409 } });
  getMyProgramApi.mockResolvedValue({ training: null, data: [] });
  render(
    <MemoryRouter initialEntries={["/supervisor/programs/99/milestones/3"]}>
      <Routes>
        <Route path="/supervisor/programs" element={<ProgramsPage />} />
        <Route path="/supervisor/programs/:programId/milestones/:milestoneId" element={<MilestoneWorkspace />} />
      </Routes>
    </MemoryRouter>,
  );
  await screen.findByText("There is currently no active training program.");
  expect(getTaskCandidatesApi).not.toHaveBeenCalled();
});
