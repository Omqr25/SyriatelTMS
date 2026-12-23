import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, expect, it, vi } from "vitest";
import { MemoryRouter, Route, Routes } from "react-router-dom";
import api from "../../../Api/axios";
import i18n from "../../../i18n";
import DashboardPage from "./DashboardPage";
import HistoricalRecordsPage from "../workspace/HistoricalRecordsPage";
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
const analytics = "dashboard/hr/analytics";
const statistics = { applicants: 4, completed_trainees: 1, survey_participation: { numerator: 1, denominator: 2, percent: 50 } };
const department = { id: 7, name: "Engineering", enrolled: 1 };
const wrap = (data) => Promise.resolve({ data: { data } });

function mockAnalytics({ report = {}, overviewPrograms = programs } = {}) {
  api.get.mockImplementation((path, { params } = {}) => {
    const program = programs.find((row) => String(row.id) === params?.program_id);
    const timeline = {
      data: (program ? [program] : programs).map((row) => ({ ...row, phase: row.lifecycle_phase })),
      current_page: 1,
      last_page: 1,
    };
    if (path === "dashboard/hr/overview") {
      const year = Number(params?.year || 2026);
      const rows = overviewPrograms.map((row) => ({ ...row, phase: row.lifecycle_phase }))
        .filter((row) => !params?.year || row.start_date.startsWith(`${year}-`));
      const register = rows.filter((row) => row.start_date.startsWith(`${year}-`));
      const page = Number(params?.register_page || 1);
      return wrap({
        statistics,
        timeline: { ...timeline, data: rows },
        training_register: {
          year,
          programs: { data: register.slice((page - 1) * 6, page * 6), current_page: page, last_page: Math.ceil(register.length / 6) },
        },
        today: "2026-12-07",
        years: [2026, "2025", 2018],
      });
    }
    if (path === `${analytics}/options`) return wrap(programs);
    if (path === `${analytics}/supervisors`) return wrap([
      { id: 8, name: "Engineering supervisor", enrolled: 1 },
      ...(!params.department ? [{ id: 9, name: "Support supervisor", enrolled: 1 }] : []),
    ]);
    if (path === "hr/historical-records/11") return Promise.resolve({ data: { program: programs[0], applicants: 4, trainees: 1, english_recorded: 1, english_missing: 0 } });
    if (path.includes("/history/")) return Promise.resolve({ data: { data: [], current_page: 1, last_page: 1 } });
    if (path === analytics) return wrap({
      program, statistics: program ? { ...statistics, applicants: program.applicants } : statistics,
      timeline, program_status: { in_progress: 1, completed: 1 }, departments: [department],
      certificates: program ? {} : null, today: "2026-12-07", ...report,
    });
    throw new Error(`Unexpected request ${path}`);
  });
}

it("filters by years with or without programs and clears the year without changing the phase", async () => {
  await i18n.changeLanguage("en");
  mockAnalytics();
  render(<MemoryRouter initialEntries={["/hr/dashboard?year=2026&phase=in_progress&timeline_page=2&register_page=2"]}><DashboardPage /></MemoryRouter>);
  await screen.findByRole("heading", { name: "Training Register", exact: true });

  const trigger = screen.getByRole("button", { name: "Training start year – 2026" });
  fireEvent.click(trigger);
  const calendar = within(screen.getByRole("group", { name: "Training start year" }));
  expect(calendar.getByRole("button", { name: "2026" }).getAttribute("aria-pressed")).toBe("true");
  expect(calendar.getByRole("button", { name: "2024" }).disabled).toBe(false);
  expect(document.querySelector('input[type="date"]')).toBeNull();
  fireEvent.click(calendar.getByRole("button", { name: "Earlier years" }));
  expect(calendar.getByText("2010–2019")).toBeTruthy();
  expect(calendar.getByRole("button", { name: "2018" }).disabled).toBe(false);
  fireEvent.click(calendar.getByRole("button", { name: "Later years" }));
  expect(calendar.getByText("2020–2029")).toBeTruthy();

  const year = calendar.getByRole("button", { name: "2025" });
  year.focus();
  fireEvent.keyDown(year, { key: "Escape" });
  expect(screen.queryByRole("group", { name: "Training start year" })).toBeNull();
  expect(document.activeElement).toBe(trigger);

  fireEvent.click(trigger);
  fireEvent.click(screen.getByRole("button", { name: "2024", exact: true }));
  await waitFor(() => expect(api.get).toHaveBeenLastCalledWith("dashboard/hr/overview",
    expect.objectContaining({ params: { year: "2024", phase: "in_progress", timeline_page: 1, register_page: 1 } })));
  expect(await screen.findAllByText(i18n.t("hr:workspace.noRecords"))).toHaveLength(2);

  fireEvent.click(screen.getByRole("button", { name: "Training start year – 2024" }));
  fireEvent.click(screen.getByRole("button", { name: "2025", exact: true }));
  await waitFor(() => expect(api.get).toHaveBeenLastCalledWith("dashboard/hr/overview",
    expect.objectContaining({ params: { year: "2025", phase: "in_progress", timeline_page: 1, register_page: 1 } })));

  fireEvent.click(screen.getByRole("button", { name: "Training start year – 2025" }));
  fireEvent.click(screen.getByRole("button", { name: "All years", exact: true }));
  await waitFor(() => expect(api.get).toHaveBeenLastCalledWith("dashboard/hr/overview",
    expect.objectContaining({ params: { phase: "in_progress", timeline_page: 1, register_page: 1 } })));
  expect(document.activeElement).toBe(screen.getByRole("button", { name: "Training start year – All years" }));
});

it("stops the portfolio calendar at 2000 and clears older year bookmarks", async () => {
  await i18n.changeLanguage("en");
  mockAnalytics();
  render(<MemoryRouter initialEntries={["/hr/dashboard?year=1999&phase=in_progress&timeline_page=2&register_page=2"]}><DashboardPage /></MemoryRouter>);
  await screen.findByRole("heading", { name: "Training Register", exact: true });
  expect(api.get).toHaveBeenLastCalledWith("dashboard/hr/overview",
    expect.objectContaining({ params: { phase: "in_progress", timeline_page: 1, register_page: 1 } }));

  fireEvent.click(screen.getByRole("button", { name: "Training start year – All years" }));
  const calendar = within(screen.getByRole("group", { name: "Training start year" }));
  const earlier = calendar.getByRole("button", { name: "Earlier years" });
  fireEvent.click(earlier);
  fireEvent.click(earlier);
  expect(calendar.getByText("2000–2009")).toBeTruthy();
  expect(earlier.disabled).toBe(true);
  expect(calendar.queryByRole("button", { name: "1999" })).toBeNull();
  fireEvent.click(calendar.getByRole("button", { name: "2000", exact: true }));
  await waitFor(() => expect(api.get).toHaveBeenLastCalledWith("dashboard/hr/overview",
    expect.objectContaining({ params: { year: "2000", phase: "in_progress", timeline_page: 1, register_page: 1 } })));
});

it("keeps the register on this year and pages it separately from the program comparison", async () => {
  await i18n.changeLanguage("en");
  const currentPrograms = Array.from({ length: 7 }, (_, index) => ({ ...programs[1], id: 21 + index, name: `Current cohort ${index + 1}` }));
  mockAnalytics({ overviewPrograms: [programs[0], ...currentPrograms] });
  render(<MemoryRouter initialEntries={["/hr/dashboard"]}><DashboardPage /></MemoryRouter>);

  const chart = within(await screen.findByRole("group", { name: "Training Register" }));
  expect(chart.getByText("2026", { exact: true })).toBeTruthy();
  expect(chart.getAllByRole("link", { name: /^Current cohort \d+$/ })).toHaveLength(6);
  expect(chart.queryByRole("link", { name: "2025 cohort", exact: true })).toBeNull();
  expect(screen.getByRole("link", { name: "2025 cohort", exact: true })).toBeTruthy();

  fireEvent.click(chart.getByRole("button", { name: "Next page" }));
  const next = within(await screen.findByRole("group", { name: "Training Register" }));
  expect(next.getByRole("link", { name: "Current cohort 7", exact: true })).toBeTruthy();
  expect(next.queryByRole("link", { name: "Current cohort 1", exact: true })).toBeNull();
  expect(screen.getByRole("link", { name: "Current cohort 1", exact: true })).toBeTruthy();
  expect(api.get).toHaveBeenLastCalledWith("dashboard/hr/overview",
    expect.objectContaining({ params: { timeline_page: 1, register_page: "2" } }));

  fireEvent.click(screen.getByRole("button", { name: "Training start year – All years" }));
  const picker = within(screen.getByRole("group", { name: "Training start year" }));
  fireEvent.click(picker.getByRole("button", { name: "2025", exact: true }));
  const older = within(await screen.findByRole("group", { name: "Training Register" }));
  expect(older.getByRole("link", { name: "2025 cohort", exact: true })).toBeTruthy();
  expect(older.getByText("2025", { exact: true })).toBeTruthy();
});

it("preserves the portfolio and scopes the unified analytics sections to one program", async () => {
  await i18n.changeLanguage("en");
  mockAnalytics();
  render(<MemoryRouter initialEntries={["/hr/dashboard"]}><DashboardPage /></MemoryRouter>);

  expect(screen.getAllByRole("tab").map((tab) => tab.textContent)).toEqual([
    "Portfolio Overview", "Administrative Analytics",
  ]);
  expect(screen.getByRole("heading", { name: "Portfolio Overview" })).toBeTruthy();
  const [timelineLink, comparisonLink] = await screen.findAllByRole("link", { name: "2026 cohort", exact: true });
  expect(timelineLink.getAttribute("href")).toBe(comparisonLink.getAttribute("href"));
  expect(screen.getByRole("heading", { name: "Training Register", exact: true })).toBeTruthy();
  expect(screen.queryByRole("heading", { name: "Training program register" })).toBeNull();
  expect(screen.queryByRole("table")).toBeNull();

  fireEvent.click(screen.getByRole("link", { name: "2025 cohort", exact: true }));
  expect(await screen.findByRole("heading", { name: "2025 cohort", level: 1 })).toBeTruthy();
  expect(screen.queryByText("Historical · read-only")).toBeNull();
  expect(screen.getByRole("button", { name: "Historical Records" }).hasAttribute("data-floating-action")).toBe(true);
  for (const name of ["Reports", "Issue certificates", "View certificates"]) {
    expect(screen.queryByRole("link", { name })).toBeNull();
  }
  expect(screen.getByText("91 days total")).toBeTruthy();
  expect(screen.getByRole("heading", { name: "Program Timeline" })).toBeTruthy();

  const tabs = within(screen.getByRole("tablist", { name: "Analytics sections" }));
  expect(tabs.getAllByRole("tab").map((tab) => tab.textContent)).toEqual([
    "Training Program Status", "Recruitment & Admission", "Training Performance",
    "Trainee Distribution by Department", "Surveys & Certificates",
  ]);
  fireEvent.click(tabs.getByRole("tab", { name: "Recruitment & Admission" }));
  expect(screen.getByRole("heading", { name: "Application decisions" })).toBeTruthy();
  expect(screen.getByRole("heading", { name: "Admission activity" })).toBeTruthy();
  expect(screen.getByText("Scheduled interviews")).toBeTruthy();
  expect(screen.queryByText("Accepted applications without enrollment")).toBeNull();
  fireEvent.click(screen.getByRole("button", { name: "Training program 2025 cohort" }));
  fireEvent.click(screen.getByRole("option", { name: /2026 cohort/ }));
  expect(await screen.findByRole("heading", { name: "Application decisions" })).toBeTruthy();
  expect(screen.getByRole("heading", { name: "2026 cohort", level: 1 })).toBeTruthy();
  expect(screen.queryByRole("button", { name: "Historical Records" })).toBeNull();
  expect(screen.queryByRole("region", { name: "Historical records" })).toBeNull();
  expect(screen.queryByText("Historical · read-only")).toBeNull();
  expect(api.get).toHaveBeenLastCalledWith(analytics, expect.objectContaining({ params: { program_id: "12", timeline_page: 1 } }));

  fireEvent.click(tabs.getByRole("tab", { name: "Trainee Distribution by Department" }));
  const departmentLink = screen.getByRole("button", { name: "Engineering" });
  expect(screen.queryByRole("dialog")).toBeNull();
  expect(api.get.mock.calls.some(([path]) => path.endsWith("/supervisors"))).toBe(false);
  departmentLink.focus();
  fireEvent.click(departmentLink);
  const dialog = screen.getByRole("dialog", { name: "Trainee Allocation by Supervisor" });
  expect(await within(dialog).findByText("Engineering supervisor")).toBeTruthy();
  expect(screen.queryByText("Support supervisor")).toBeNull();
  expect(api.get).toHaveBeenLastCalledWith(`${analytics}/supervisors`, expect.objectContaining({ params: { program_id: "12", department: 7 } }));

  fireEvent.click(within(dialog).getByRole("button", { name: "All departments" }));
  expect(await within(dialog).findByText("Support supervisor")).toBeTruthy();
  expect(api.get).toHaveBeenLastCalledWith(`${analytics}/supervisors`, expect.objectContaining({ params: { program_id: "12" } }));
  fireEvent.keyDown(dialog, { key: "Escape" });
  expect(screen.queryByRole("dialog")).toBeNull();
  expect(document.activeElement).toBe(departmentLink);

  fireEvent.click(screen.getByRole("button", { name: "Training program 2026 cohort" }));
  fireEvent.click(screen.getByRole("option", { name: "All training programs" }));
  fireEvent.click(await screen.findByRole("button", { name: "Trainee Allocation by Supervisor" }));
  expect(await within(screen.getByRole("dialog")).findByText("Support supervisor")).toBeTruthy();
  expect(api.get).toHaveBeenLastCalledWith(`${analytics}/supervisors`, expect.objectContaining({ params: {} }));
});

it("preserves a legacy department link and renders the mandatory Arabic labels", async () => {
  await i18n.changeLanguage("ar");
  mockAnalytics();
  render(<MemoryRouter initialEntries={["/hr/dashboard?tab=executive&program_id=12&department=7"]}><DashboardPage /></MemoryRouter>);

  const mainTabs = within(screen.getByRole("tablist", { name: "لوحة التحكم" }));
  expect(mainTabs.getAllByRole("tab").map((tab) => tab.textContent)).toEqual(["ملخص البرامج", "التحليل الإداري"]);
  const dialog = await screen.findByRole("dialog", { name: "توزيع المتدربين على المشرفين" });
  expect(await within(dialog).findByText("Engineering supervisor")).toBeTruthy();
  expect(screen.getByRole("heading", { name: "توزيع المتدربين على الأقسام" })).toBeTruthy();
  expect(screen.getByRole("heading", { name: "توزيع المتدربين على المشرفين" })).toBeTruthy();
  expect(api.get).toHaveBeenCalledWith(`${analytics}/supervisors`, expect.objectContaining({ params: { program_id: "12", department: 7 } }));

  fireEvent.keyDown(dialog, { key: "Escape" });
  expect(screen.queryByRole("dialog")).toBeNull();
  fireEvent.click(screen.getByRole("tab", { name: "حالة البرامج التدريبية" }));
  expect(screen.getByRole("heading", { name: "الجدول الزمني للبرنامج" })).toBeTruthy();
  expect(screen.getByRole("tab", { name: "الاستقطاب والقبول" })).toBeTruthy();
  expect(screen.getByRole("tab", { name: "أداء التدريب" })).toBeTruthy();
});

it("refreshes the current scope when the dashboard regains focus", async () => {
  await i18n.changeLanguage("en");
  mockAnalytics();
  render(<MemoryRouter initialEntries={["/hr/dashboard?tab=program&training_program_id=12&section=recruitment"]}><DashboardPage /></MemoryRouter>);
  expect(await screen.findByRole("heading", { name: "Application decisions" })).toBeTruthy();

  mockAnalytics({ report: { statistics: { ...statistics, applicants: 37 } } });
  fireEvent.focus(window);
  await waitFor(() => expect(screen.getAllByText("37").length).toBeGreaterThan(0));
  expect(api.get).toHaveBeenLastCalledWith(analytics, expect.objectContaining({ params: { program_id: "12", timeline_page: 1 } }));
});

it("keeps historical records accessible through existing dashboard links", async () => {
  await i18n.changeLanguage("en");
  mockAnalytics();
  render(<MemoryRouter initialEntries={["/hr/dashboard?tab=analytics&training_program_id=11&records=applicants"]}>
    <DashboardPage />
  </MemoryRouter>);
  const history = await screen.findByRole("region", { name: "Historical records" });
  expect(document.activeElement).toBe(history);
  expect(within(history).getByRole("combobox", { name: "Record type" })).toBeTruthy();
});

it("opens the selected program's records and returns to the same analytics section", async () => {
  await i18n.changeLanguage("en");
  mockAnalytics();
  const url = "/hr/dashboard?tab=analytics&training_program_id=11&section=recruitment";
  render(<MemoryRouter initialEntries={[url]}>
    <Routes>
      <Route path="/hr/dashboard" element={<DashboardPage />} />
      <Route path="/hr/historical-records/:programId" element={<HistoricalRecordsPage />} />
    </Routes>
  </MemoryRouter>);
  fireEvent.click(await screen.findByRole("button", { name: "Historical Records" }));
  expect(await screen.findByRole("tablist", { name: "Historical Records" })).toBeTruthy();
  const back = await screen.findByRole("link", { name: "Administrative Analytics" });
  expect(back.getAttribute("href")).toBe(url);
  fireEvent.click(back);
  expect(await screen.findByRole("heading", { name: "Application decisions" })).toBeTruthy();
});
