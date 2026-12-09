import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import { MemoryRouter } from "react-router-dom";
import api from "../../../Api/axios";
import i18n from "../../../i18n";
import DashboardPage from "./DashboardPage";
import ProgramHistory from "../workspace/ProgramHistory";

vi.mock("../../../Api/axios", () => ({ default: { get: vi.fn() } }));
vi.mock("../../../context/AuthContext", () => ({ useAuth: () => ({ user: { sub: 8 } }) }));
afterEach(() => {
  cleanup();
  sessionStorage.clear();
  vi.clearAllMocks();
});

it("opens historical announcements in a dialog and returns focus to the details button", async () => {
  await i18n.changeLanguage("ar");
  api.get.mockResolvedValue({ data: { data: [{ id: 8, name: "إعلان قديم", status: "published",
    details: { description: "نص الإعلان", audience_count: 3 } }], current_page: 1, last_page: 1 } });
  render(<MemoryRouter><ProgramHistory program={programs[0]} initial="announcements" /></MemoryRouter>);
  expect(await screen.findByText("منشور")).toBeTruthy();
  const details = screen.getByRole("button", { name: "التفاصيل" });
  expect(screen.queryByText("نص الإعلان")).toBeNull();
  details.focus();
  fireEvent.click(details);
  const dialog = screen.getByRole("dialog", { name: "إعلان قديم" });
  expect(within(dialog).getByText("نص الإعلان")).toBeTruthy();
  expect(within(dialog).getByText("المستلمون")).toBeTruthy();
  fireEvent.keyDown(dialog, { key: "Escape" });
  expect(screen.queryByRole("dialog")).toBeNull();
  expect(document.activeElement).toBe(details);
});

const programs = [
  { id: 11, name: "2025 cohort", lifecycle_phase: "completed", registration_start: "2024-11-01", registration_end: "2024-12-01", start_date: "2025-01-01", end_date: "2025-04-01", applicants: 4, enrollments: 1, completed: 1 },
  { id: 12, name: "2026 cohort", lifecycle_phase: "in_progress", registration_start: "2025-11-01", registration_end: "2025-12-01", start_date: "2026-01-01", end_date: "2026-12-31", applicants: 0, enrollments: 0 },
];
const statistics = { applicants: 4, completed_trainees: 1 };
const department = { id: 7, name: "Engineering", enrolled: 1 };
const wrap = (data) => Promise.resolve({ data: { data } });

it("keeps historical cohorts in the general view and switches to an independent program", async () => {
  await i18n.changeLanguage("en");
  api.get.mockImplementation((path) => {
    if (path === "dashboard/hr/executive/options") return wrap(programs);
    if (path === "dashboard/hr/executive/overview") {
      return wrap({ statistics, timeline: { data: [] }, departments: [department] });
    }
    if (path === "dashboard/hr/executive/departments/7") return wrap([{ id: 8, name: "Training supervisor", enrolled: 1 }]);
    if (path === "dashboard/hr/overview") {
      return wrap({ statistics, programs: { data: programs.map((p) => ({ ...p, phase: p.lifecycle_phase })), current_page: 1, last_page: 1 }, activity: [], recruitment: [] });
    }
    if (path === "/training_program/management/list") return wrap({ programs });
    if (path.includes("/history/")) return Promise.resolve({ data: { data: [], current_page: 1, last_page: 1 } });
    const program = programs.find((row) => path.endsWith(String(row.id)));
    return wrap({ program, timeline: { ...program, phase: program.lifecycle_phase }, statistics: { applicants: program.applicants },
      departments: [department], certificates: {}, today: "2026-12-07" });
  });

  render(<MemoryRouter initialEntries={["/hr/dashboard"]}><DashboardPage /></MemoryRouter>);
  expect(screen.getAllByRole("tab").map((tab) => tab.textContent)).toEqual([
    "Portfolio Overview", "Program Analytics", "Executive Analytics",
  ]);
  expect(screen.getByRole("heading", { name: "Portfolio Overview" })).toBeTruthy();
  expect((await screen.findAllByText("2025 cohort")).length).toBeGreaterThan(0);
  const register = within(screen.getByRole("table"));
  const row = within(register.getByRole("row", { name: /2025 cohort/ }));
  const links = row.getAllByRole("link");
  expect(links).toEqual([row.getByRole("link", { name: "2025 cohort" })]);
  fireEvent.click(links[0]);
  expect(await screen.findByText("Historical · read-only")).toBeTruthy();
  expect(screen.getByRole("link", { name: "Issue certificates" }).getAttribute("href"))
    .toBe("/hr/certificates?tab=issuance&program=11&training_program_id=11");
  expect(screen.getByRole("link", { name: "View certificates" }).getAttribute("href"))
    .toBe("/hr/certificates?tab=archive&archiveProgram=11&training_program_id=11");
  expect(screen.getByRole("heading", { name: "Program Analytics" })).toBeTruthy();
  const tabs = within(screen.getByRole("tablist", { name: "Program Analytics" }));
  expect(tabs.getAllByRole("tab").map((tab) => tab.textContent)).toEqual([
    "Program Summary", "Recruitment & Admission", "Training Performance", "Trainee Distribution", "Surveys & Certificates",
  ]);
  fireEvent.click(tabs.getByRole("tab", { name: "Recruitment & Admission" }));
  expect(screen.getByRole("heading", { name: "Application decisions" })).toBeTruthy();
  fireEvent.click(screen.getByRole("button", { name: "Training program 2025 cohort" }));
  fireEvent.click(screen.getByRole("option", { name: /2026 cohort/ }));
  expect(await screen.findByRole("heading", { name: "Application decisions" })).toBeTruthy();
  expect(screen.queryByText("Track training activities and outcomes for this program.")).toBeNull();
  expect(screen.queryByText("hr:workspace.phaseInfo.in_progress")).toBeNull();
  expect(screen.queryByText("Historical · read-only")).toBeNull();
  expect(api.get).toHaveBeenCalledWith("dashboard/hr/programs/12", expect.any(Object));
  fireEvent.click(screen.getByRole("tab", { name: "Trainee Distribution", exact: true }));
  fireEvent.click(screen.getByRole("button", { name: "Engineering" }));
  expect(await screen.findByText("Training supervisor")).toBeTruthy();
  expect(screen.getByRole("heading", { name: "Executive Analytics" })).toBeTruthy();
  expect(api.get).toHaveBeenCalledWith("dashboard/hr/executive/departments/7", expect.objectContaining({ params: { program_id: "12" } }));
});
