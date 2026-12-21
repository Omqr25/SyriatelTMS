import { afterEach, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { MemoryRouter, Route, Routes } from "react-router-dom";
import {
  getMyProgramApi,
  getProgramApi,
  getTaskCandidatesApi,
} from "../../../Api/SupervisorApi/supervisorApi";
import MilestoneWorkspace from "./MilestoneWorkspace";
import ProgramsPage from "./ProgramsPage";

vi.mock("../../../Api/SupervisorApi/supervisorApi", () => ({
  getMyProgramApi: vi.fn(),
  getProgramApi: vi.fn(),
  getTaskCandidatesApi: vi.fn(),
}));
vi.mock("react-i18next", () => ({
  useTranslation: () => ({
    t: (key, values) => key === "progressText" ? `${values.completed} of ${values.total} assignments complete` : key,
    i18n: { language: "en", dir: () => "ltr" },
  }),
}));

afterEach(cleanup);

it("defaults to the current plan and opens historical milestones without write actions", async () => {
  const current = { id: 1, start_date: "2001-01-01", deadline: "2098-01-01", title: "Current plan", historical: false, can_update: true, can_delete: true, phases: [{ id: 8, name: "Empty milestone", tasks: [] }] };
  const second = { id: 9, start_date: "2098-01-02", deadline: "2099-01-01", title: "Another current plan", historical: false };
  const past = {
    id: 2, title: "Past plan", historical: true, can_update: false, can_delete: false, can_assign_tasks: false,
    phases: [{
      id: 3,
      name: "Past milestone",
      tasks: [{ id: 4, name: "Archived task", status: "completed", trainee: { id: 5, name: "Leen" } }],
    }],
  };
  getMyProgramApi.mockResolvedValue({ cycle_id: 1, cycles: [{ id: 1 }], data: [past, second, current], can_create: false });
  getProgramApi.mockImplementation(async id => ({ data: [current, past, second].find(item => item.id === Number(id)) }));

  render(
    <MemoryRouter initialEntries={["/supervisor/programs"]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path="/supervisor/programs" element={<ProgramsPage />} />
        <Route path="/supervisor/programs/:programId/milestones/:milestoneId" element={<MilestoneWorkspace />} />
      </Routes>
    </MemoryRouter>,
  );

  await screen.findByRole("heading", { name: current.title });
  expect(screen.getByRole("button", { name: "editProgram" })).toBeTruthy();
  await screen.findByRole("heading", { name: second.title });
  expect(screen.getByRole("progressbar", { name: "Empty milestone" }).value).toBe(0);
  expect(screen.queryByRole("combobox", { name: "cycle" })).toBeNull();
  expect(screen.getByRole("combobox").value).toBe("1");
  fireEvent.change(screen.getByRole("combobox"), { target: { value: "9" } });
  expect((await screen.findByRole("combobox")).value).toBe("9");
  expect(screen.queryByText("noActivePlan")).toBeNull();
  fireEvent.click(screen.getByRole("tab", { name: "previousPlans" }));
  await screen.findByRole("heading", { name: past.title });
  const panel = screen.getByRole("tabpanel");
  expect(within(panel).queryByRole("button", { name: "editProgram" })).toBeNull();
  expect(within(panel).queryByRole("button", { name: "deleteProgram" })).toBeNull();
  expect(within(panel).getByRole("progressbar", { name: "Past milestone" }).value).toBe(100);
  fireEvent.click(screen.getByRole("link", { name: /Past milestone.*1 of 1 assignments complete/ }));

  fireEvent.click(await screen.findByRole("link", { name: /Leen/ }));
  const task = await screen.findByRole("link", { name: /Archived task/ });
  expect(task.getAttribute("href")).toBe("/supervisor/tasks/details/4");
  expect(screen.queryByRole("button", { name: "newDraft" })).toBeNull();
  expect(screen.queryByRole("button", { name: "assignTask" })).toBeNull();
  expect(getTaskCandidatesApi).not.toHaveBeenCalled();
});

it("opens the page containing a linked program and keeps all selector options", async () => {
  const data = Array.from({ length: 5 }, (_, i) => ({ id: i + 1, title: `Plan ${i + 1}`, phases: [] }));
  getMyProgramApi.mockResolvedValue({ data });
  getProgramApi.mockImplementation(async id => ({ data: data[id - 1] }));
  render(<MemoryRouter initialEntries={["/supervisor/programs?program=5"]}><ProgramsPage /></MemoryRouter>);
  await screen.findByRole("heading", { name: "Plan 5" });
  expect(screen.getAllByRole("option")).toHaveLength(5);
  expect(screen.queryByRole("heading", { name: "Plan 1" })).toBeNull();
  fireEvent.click(screen.getByRole("button", { name: "pagination.previous" }));
  await screen.findByRole("heading", { name: "Plan 4" });
  expect(screen.getByRole("combobox").value).toBe("1");
  expect(screen.queryByRole("heading", { name: "Plan 5" })).toBeNull();
});

it("keeps upcoming plans in a gap and remembers each tab's page within the cycle", async () => {
  const data = Array.from({ length: 10 }, (_, i) => ({
    id: i + 1, title: `Plan ${i + 1}`, phases: [], can_update: true,
    start_date: i < 5 ? `2099-01-0${i + 1}` : `2000-01-0${10 - i}`,
    deadline: i < 5 ? `2099-01-0${i + 1}` : `2000-01-0${10 - i}`,
  }));
  const cycles = [{ id: 1, name: "First" }, { id: 2, name: "Next" }];
  getMyProgramApi.mockImplementation(async ({ params }) => ({
    data: params.training_program_id === "2" ? [] : [...data].reverse(),
    cycle_id: Number(params.training_program_id), cycles,
  }));
  getProgramApi.mockImplementation(async id => ({ data: data[id - 1] }));
  render(<MemoryRouter initialEntries={["/supervisor/programs?training_program_id=1"]}><ProgramsPage /></MemoryRouter>);
  await screen.findByRole("heading", { name: "Plan 1" });
  expect(screen.getByText("noActivePlan")).toBeTruthy();
  const picker = () => screen.getByRole("combobox", { name: "cycle" });
  expect(screen.getByRole("tablist").nextElementSibling.contains(picker())).toBe(true);
  expect(screen.getByRole("tabpanel").previousElementSibling.contains(picker())).toBe(true);
  const next = () => fireEvent.click(screen.getByRole("button", { name: "pagination.next" }));
  const tab = name => fireEvent.click(screen.getByRole("tab", { name }));
  next();
  await screen.findByRole("heading", { name: "Plan 5" });
  tab("previousPlans");
  await screen.findByRole("heading", { name: "Plan 6" });
  next();
  await screen.findByRole("heading", { name: "Plan 10" });
  expect(screen.getByRole("button", { name: "editProgram" })).toBeTruthy();
  tab("currentUpcoming");
  await screen.findByRole("heading", { name: "Plan 5" });
  tab("previousPlans");
  await screen.findByRole("heading", { name: "Plan 10" });
  fireEvent.change(picker(), { target: { value: "2" } });
  await screen.findByText("noPreviousPlans");
  expect(picker().value).toBe("2");
  tab("currentUpcoming");
  await screen.findByText("noActivePlan");
  expect(picker().value).toBe("2");
});
