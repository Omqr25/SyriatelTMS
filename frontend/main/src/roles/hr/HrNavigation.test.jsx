import api from "../../Api/axios";
import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { useEffect } from "react";
import { MemoryRouter, useLocation, useNavigate } from "react-router-dom";
import { afterEach, expect, it, vi } from "vitest";
import { getInbox, getUnreadCount, markNotificationRead } from "../../Api/notificationApi";
import AppRouter from "../../routes/AppRouter";
import i18n from "../../i18n";

vi.mock("../../context/AuthContext", () => ({
  useAuth: () => ({ user: { sub: 1, roles: ["HR"] }, logout: vi.fn() }),
}));
vi.mock("../../Api/notificationApi", () => ({
  getInbox: vi.fn(),
  getUnreadCount: vi.fn(),
  markNotificationRead: vi.fn(),
  markAllNotificationsRead: vi.fn(),
}));
// Scope selection is covered by DashboardPage.test.jsx; these tests exercise shell routing.
vi.mock("./workspace/ProgramWorkspace", () => ({
  ProgramWorkspace: ({ children }) => children,
  useProgramWorkspace: () => null,
}));
vi.mock("./pages/DashboardPage", async original => ({ ...await original(), default: () => <p>Dashboard content</p> }));
vi.mock("./pages/ApplicantsPage", () => ({ default: () => <p>Applicant list content</p> }));
vi.mock("./pages/MatchingPlacementsPage", () => ({ default: () => <p>Matching content</p> }));
vi.mock("./pages/EnglishScoreImportsPage", () => ({ default: () => <p>Imports content</p> }));
vi.mock("./pages/AssignedRequestsPage", () => ({ default: () => <p>Assigned content</p> }));
vi.mock("./pages/InterviewsPage", () => ({ default: () => <p>Interview content</p> }));
vi.mock("./pages/TraineesPage", () => ({ default: () => <p>Trainee list content</p> }));
vi.mock("./pages/EvaluationsPage", () => ({ default: () => <p>Evaluation content</p> }));
vi.mock("../../features/attendance/AttendancePage", async (original) => ({ ...await original(), HrAttendancePage: () => <p>Attendance content</p> }));
vi.mock("./pages/AnnouncementsPage", () => ({ default: () => <p>Announcements content</p> }));
vi.mock("../../features/surveys/hr/HrSurveysPage", () => ({ default: () => <p>Surveys content</p> }));
vi.mock("./pages/GalleryPage", () => ({ default: () => <p>Gallery content</p> }));
vi.mock("./pages/SupervisorsPage", () => ({ default: () => <p>Supervisors content</p> }));
vi.mock("./pages/DepartmentsPage", () => ({ default: () => <p>Departments content</p> }));
vi.mock("./pages/Registration", () => ({ default: () => <p>Registration content</p> }));
vi.mock("./pages/ReportsPage", () => ({ default: () => <p>Reports content</p> }));
const confirmTemplateSwitch = vi.hoisted(() => vi.fn());
vi.mock("../../features/certificates/templates/CertificateTemplatesTab", () => ({
  default: function CertificateTemplatesTab({ guard }) {
    useEffect(() => {
      guard.current = confirmTemplateSwitch;
      return () => { guard.current = null; };
    }, [guard]);
    return <p>Templates content</p>;
  },
}));
vi.mock("../../features/certificates/CertificateIssuanceTab", () => ({ default: () => <p>Issuance content</p> }));
vi.mock("../../features/certificates/CertificateArchiveTab", () => ({ default: () => <p>Archive content</p> }));

afterEach(() => {
  cleanup();
  sessionStorage.clear();
  vi.resetAllMocks();
  vi.unstubAllGlobals();
});

const sidebar = [
  ["Dashboard", "لوحة التحكم", "dashboard", []],
  ["Applicant Management", "إدارة المتقدمين", "applicants", [
    ["Applicants", "المتقدمين", "Applicant list"],
    ["Vacancy Matching", "مطابقة الشواغر", "Matching"],
    ["Import English Scores", "استيراد درجات الإنجليزية", "Imports"],
  ]],
  ["Admissions", "إجراءات القبول", "admissions", [
    ["Assigned Applications", "الطلبات المسندة", "Assigned"],
    ["Interviews", "المقابلات", "Interview"],
  ]],
  ["Trainee Management", "إدارة المتدربين", "trainees", [
    ["Trainees", "المتدربين", "Trainee list"],
    ["Evaluations", "التقييمات", "Evaluation"],
    ["Absences & Leaves", "الغياب والإجازات", "Attendance"],
  ]],
  ["Content Management", "إدارة المحتوى", "content", [
    ["Announcements", "الإعلانات", "Announcements"], ["Photo Gallery", "معرض الصور", "Gallery"],
    ["Surveys", "الاستبيانات", "Surveys"],
  ]],
  ["Organizational Structure", "الهيكل التنظيمي", "organization", [
    ["Departments", "الأقسام", "Departments"], ["Supervisors", "المشرفون", "Supervisors"],
  ]],
  ["Training Programs", "البرامج التدريبية", "training-programs", [], "Registration"],
  ["Reports", "التقارير", "reports", []],
  ["Certificates", "الشهادات", "certificates", [], "Templates"],
];

function Location() {
  const { pathname, search, hash } = useLocation();
  const navigate = useNavigate();
  return (
    <>
      <output data-testid="location">{pathname}{search}{hash}</output>
      <button onClick={() => navigate(-1)}>Browser Back</button>
      <button onClick={() => navigate(1)}>Browser Forward</button>
    </>
  );
}

async function open(path, language = "en") {
  await i18n.changeLanguage(language);
  return render(<MemoryRouter initialEntries={[path]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
    <AppRouter /><Location />
  </MemoryRouter>);
}

it.each(["en", "ar"])("renders exactly nine sidebar entries and each tab in %s", async (language) => {
  getUnreadCount.mockResolvedValue(0);
  await open("/hr/dashboard", language);
  const labelIndex = language === "en" ? 0 : 1;
  const nav = within(screen.getByRole("navigation"));
  expect(nav.getAllByRole("link").map((link) => link.textContent)).toEqual(sidebar.map((row) => row[labelIndex]));
  for (const row of sidebar) {
    const link = nav.getByRole("link", { name: row[labelIndex], exact: true });
    expect(link.getAttribute("href")).toBe(`/hr/${row[2]}`);
    fireEvent.click(link);
    expect(link.getAttribute("aria-current")).toBe("page");
    expect(screen.getByRole("heading", { name: row[labelIndex], level: 2 })).toBeTruthy();
    if (!row[3].length) expect(screen.getByText(`${row[4] ?? row[0]} content`)).toBeTruthy();
    else {
      expect(screen.getAllByRole("tab").map((tab) => tab.textContent)).toEqual(row[3].map((tab) => tab[labelIndex]));
      for (const tab of row[3]) {
        fireEvent.click(screen.getByRole("tab", { name: tab[labelIndex], exact: true }));
        expect(within(screen.getByRole("tabpanel")).getByText(`${tab[2]} content`)).toBeTruthy();
      }
    }
  }
});

it("keeps independent tab URLs through switches, Back, Forward and refresh", async () => {
  getUnreadCount.mockResolvedValue(0);
  const page = await open("/hr/placements?program=5&run=91&tab=positions#record");
  const address = () => screen.getByTestId("location").textContent;
  const matching = address();
  const url = new URL(matching, "http://localhost");
  expect(url.pathname).toBe("/hr/applicants");
  expect(url.hash).toBe("#record");
  expect(Object.fromEntries(url.searchParams)).toEqual({ tab: "matching", program: "5", run: "91", section: "positions" });
  fireEvent.click(screen.getByRole("tab", { name: "Applicants" }));
  expect(address()).toBe("/hr/applicants?tab=list");
  fireEvent.keyDown(screen.getByRole("tab", { name: "Applicants" }), { key: "ArrowRight" });
  expect(screen.getByRole("tab", { name: "Vacancy Matching" }).getAttribute("aria-selected")).toBe("true");
  expect(address()).toBe(matching);
  fireEvent.click(screen.getByRole("tab", { name: "Import English Scores" }));
  expect(address()).toBe("/hr/applicants?tab=english-scores");
  fireEvent.click(screen.getByRole("button", { name: "Browser Back" }));
  expect(address()).toBe(matching);
  fireEvent.click(screen.getByRole("button", { name: "Browser Forward" }));
  expect(address()).toBe("/hr/applicants?tab=english-scores");
  const refreshed = address();
  page.unmount();
  await open(refreshed);
  expect(screen.getByText("Imports content")).toBeTruthy();
  fireEvent.click(screen.getByRole("tab", { name: "Vacancy Matching" }));
  expect(address()).toBe(matching);
});

it("restores attendance filters and record context while prioritizing a fresh deep link", async () => {
  getUnreadCount.mockResolvedValue(0);
  const attendance = "/hr/trainees?tab=attendance&search=Leen&page=3&trainee=42&record_type=leave";
  const page = await open(attendance);
  fireEvent.click(screen.getByRole("tab", { name: "Evaluations" }));
  expect(screen.getByTestId("location").textContent).toBe("/hr/trainees?tab=evaluations");
  fireEvent.click(screen.getByRole("tab", { name: "Absences & Leaves" }));
  expect(screen.getByTestId("location").textContent).toBe(attendance);
  page.unmount();
  const deepLink = "/hr/trainees?tab=attendance&trainee=8";
  await open(deepLink);
  fireEvent.click(screen.getByRole("tab", { name: "Trainees" }));
  fireEvent.click(screen.getByRole("tab", { name: "Absences & Leaves" }));
  expect(screen.getByTestId("location").textContent).toBe(deepLink);
});

it("removes old program context from the current list and restores it on the specialized tab", async () => {
  getUnreadCount.mockResolvedValue(0);
  const matching = "/hr/applicants?tab=matching&training_program_id=17&run=42";
  await open(matching);
  fireEvent.click(screen.getByRole("tab", { name: "Applicants" }));
  expect(screen.getByTestId("location").textContent).toBe("/hr/applicants?tab=list");
  expect(screen.getByText("Applicant list content")).toBeTruthy();
  fireEvent.click(screen.getByRole("tab", { name: "Vacancy Matching" }));
  expect(screen.getByTestId("location").textContent).toBe(matching);
});

it("keeps Certificates tab context separate and respects the unsaved-template guard", async () => {
  getUnreadCount.mockResolvedValue(0);
  const archive = "/hr/certificates?tab=archive&archiveProgram=9";
  await open(archive);
  const tabList = within(screen.getByRole("tablist"));
  const templates = tabList.getAllByRole("tab")[0];
  const issuance = tabList.getAllByRole("tab")[1];
  const archiveTab = tabList.getAllByRole("tab")[2];
  expect(screen.getByText("Archive content")).toBeTruthy();
  fireEvent.click(templates);
  expect(screen.getByTestId("location").textContent).toBe("/hr/certificates?tab=templates");
  templates.focus();
  confirmTemplateSwitch.mockReturnValueOnce(false);
  fireEvent.keyDown(templates, { key: "ArrowRight" });
  expect(document.activeElement).toBe(templates);
  expect(screen.getByText("Templates content")).toBeTruthy();
  confirmTemplateSwitch.mockReturnValueOnce(true);
  fireEvent.keyDown(templates, { key: "ArrowRight" });
  expect(document.activeElement).toBe(issuance);
  expect(screen.getByTestId("location").textContent).toBe("/hr/certificates?tab=issuance");
  fireEvent.click(archiveTab);
  expect(screen.getByTestId("location").textContent).toBe(archive);
});

it.each([
  ["placements?program=5&run=91&tab=positions#record", "applicants", "matching", { program: "5", run: "91", section: "positions" }, "#record"],
  ["english-score-imports?batch=8", "applicants", "english-scores", { batch: "8" }],
  ["assigned-requests?schedule=42&training_program_id=17", "admissions", "assigned", { schedule: "42" }],
  ["interviews?feedback=21&training_program_id=17", "admissions", "interviews", { feedback: "21" }],
  ["evaluations?record=33&training_program_id=17", "trainees", "evaluations", { record: "33" }],
  ["attendance?tab=leave&trainee=42&date=2026-11-25&training_program_id=17&program_id=17", "trainees", "attendance", { trainee: "42", date: "2026-11-25", record_type: "leave" }],
  ["announcements", "content", "announcements", {}],
  ["gallery", "content", "gallery", {}],
  ["surveys?survey=12#preview", "content", "surveys", { survey: "12" }, "#preview"],
  ["supervisors", "organization", "supervisors", {}],
  ["departments", "organization", "departments", {}],
  ["registration?filter=archived", "training-programs", null, { filter: "archived" }],
])("redirects the legacy %s route and preserves its parameters", async (legacy, parent, tab, query, hash = "") => {
  getUnreadCount.mockResolvedValue(0);
  await open(`/hr/${legacy}`);
  const url = new URL(screen.getByTestId("location").textContent, "http://localhost");
  expect(url.pathname).toBe(`/hr/${parent}`);
  expect(url.hash).toBe(hash);
  expect(Object.fromEntries(url.searchParams)).toEqual(tab ? { ...query, tab } : query);
});

it("opens the inbox from the bell popover, keeps the unread badge, visits full inbox and follows a notification to its record tab", async () => {
  const notice = { id: 1, title: "Interview feedback ready", type: "interview_evaluated", metadata: { interview_id: 21 }, read: false };
  const packet = (read) => ({ data: [{ ...notice, read }], meta: { total: 1, current_page: 1, last_page: 1 } });
  getUnreadCount.mockResolvedValue(1);
  getInbox.mockResolvedValue(packet(false));
  markNotificationRead.mockImplementation(async () => {
    getInbox.mockResolvedValue(packet(true));
    getUnreadCount.mockResolvedValue(0);
  });
  await open("/hr/dashboard");
  const bell = await screen.findByRole("button", { name: /1 unread/i });
  expect(bell.getAttribute("aria-expanded")).toBe("false");
  expect(bell.getAttribute("aria-haspopup")).toBe("dialog");
  expect(bell.textContent).toBe("1");
  fireEvent.click(bell);
  const dialog = await screen.findByRole("dialog", { name: "Notifications" });
  expect(bell.getAttribute("aria-expanded")).toBe("true");
  await within(dialog).findByText(notice.title);
  expect(getInbox).toHaveBeenCalledWith(1, expect.any(AbortSignal), { limit: 5, filter: "unread" });
  fireEvent.click(within(dialog).getByRole("tab", { name: /^All$/i }));
  await within(dialog).findByText(notice.title);
  expect(getInbox).toHaveBeenCalledWith(1, expect.any(AbortSignal), { limit: 5, filter: undefined });
  expect(within(dialog).getByRole("tab", { name: /^All$/i }).textContent).toBe("All");
  expect(within(dialog).getByRole("tab", { name: /Unread/i }).textContent).toContain("1");
  expect(within(dialog).queryByText("Browser notifications")).toBeNull();
  expect(within(screen.getByRole("navigation")).queryByRole("link", { name: "Notifications" })).toBeNull();
  expect(within(dialog).getByRole("link", { name: "View all notifications" }).getAttribute("href")).toBe("/hr/notification");

  fireEvent.click(within(dialog).getByRole("button", { name: "Mark as read" }));
  expect(markNotificationRead).toHaveBeenCalledWith(1);
  await screen.findByRole("button", { name: /0 unread/i });
  expect(within(dialog).getByRole("tab", { name: /Unread/i }).textContent).toContain("0");
  expect(within(dialog).queryByRole("button", { name: "Mark as read" })).toBeNull();

  fireEvent.click(within(dialog).getByRole("link", { name: "View details" }));
  expect(screen.queryByRole("dialog")).toBeNull();
  expect(screen.getByText("Interview content")).toBeTruthy();
  expect(screen.getByTestId("location").textContent).toBe("/hr/admissions?feedback=21&tab=interviews");

  fireEvent.click(bell);
  const reopened = await screen.findByRole("dialog", { name: "Notifications" });
  await within(reopened).findByText(notice.title);
  fireEvent.click(within(reopened).getByRole("link", { name: "View all notifications" }));
  expect(screen.queryByRole("dialog")).toBeNull();
  expect(screen.getByTestId("location").textContent).toBe("/hr/notification");
  expect(screen.getByRole("heading", { name: "Notifications", level: 2 })).toBeTruthy();
  await screen.findByText(notice.title);
});

it("defaults to Departments and preserves explicit Supervisor context and history", async () => {
  getUnreadCount.mockResolvedValue(0);
  const page = await open("/hr/organization");
  expect(screen.getByRole("tab", { name: "Departments" }).getAttribute("aria-selected")).toBe("true");
  page.unmount();

  const supervisors = "/hr/organization?tab=supervisors&page=2#record";
  await open(supervisors);
  const address = () => screen.getByTestId("location").textContent;
  expect(screen.getByText("Supervisors content")).toBeTruthy();
  fireEvent.click(screen.getByRole("tab", { name: "Departments" }));
  expect(address()).toBe("/hr/organization?tab=departments");
  fireEvent.click(screen.getByRole("tab", { name: "Supervisors" }));
  expect(address()).toBe(supervisors);
  fireEvent.click(screen.getByRole("button", { name: "Browser Back" }));
  expect(address()).toBe("/hr/organization?tab=departments");
  fireEvent.click(screen.getByRole("button", { name: "Browser Forward" }));
  expect(address()).toBe(supervisors);
});

it("resolves the signed-in notification link at click time and keeps record context", async () => {
  getUnreadCount.mockResolvedValue(0);
  const request = vi.spyOn(api, "get").mockResolvedValueOnce({
    data: { data: { path: "/hr/admissions?tab=interviews&feedback=21" } },
  });
  try {
    await open("/hr/notification/42");
    expect(await screen.findByText("Interview content")).toBeTruthy();
    expect(request).toHaveBeenCalledWith("notification/42/destination", { signal: expect.any(AbortSignal) });
    expect(screen.getByTestId("location").textContent).toBe("/hr/admissions?tab=interviews&feedback=21");
  } finally {
    request.mockRestore();
  }
});

function mobileDrawer() {
  vi.stubGlobal("matchMedia", () => ({ matches: true, addEventListener: vi.fn(), removeEventListener: vi.fn() }));
  getUnreadCount.mockResolvedValue(0);
  return () => fireEvent.click(document.querySelector('[aria-controls="staff-sidebar"]'));
}

it.each(["en", "ar"])("uses the current HR tab handler and preserves the previous URL in %s", async language => {
  const show = mobileDrawer();
  const path = "/hr/applicants?tab=list&page=3#row";
  await open(path, language);
  show();
  const drawer = screen.getByRole("dialog");
  expect(drawer.querySelectorAll("nav button[aria-expanded]")).toHaveLength(7);
  expect(screen.queryByRole("tablist")).toBeNull();
  const children = drawer.querySelector("#sidebar-applicants");
  expect(children.firstElementChild.getAttribute("aria-current")).toBe("page");
  fireEvent.click(children.lastElementChild);
  expect(screen.queryByRole("dialog")).toBeNull();
  expect(screen.getByText("Imports content")).toBeTruthy();
  show();
  fireEvent.click(children.firstElementChild);
  expect(screen.getByTestId("location").textContent).toBe(path);
  expect(screen.getByRole("tabpanel").getAttribute("aria-labelledby")).toBe("hr-tab-list");
});

it("keeps the drawer open after cancelling a template switch and closes on acceptance", async () => {
  const show = mobileDrawer();
  await open("/hr/certificates?tab=invalid");
  show();
  const archive = document.querySelector("#sidebar-certificates").lastElementChild;
  confirmTemplateSwitch.mockReturnValueOnce(false).mockReturnValueOnce(true);
  fireEvent.click(archive);
  expect(screen.getByRole("dialog")).toBeTruthy();
  expect(screen.getByText("Templates content")).toBeTruthy();
  fireEvent.click(archive);
  expect(screen.queryByRole("dialog")).toBeNull();
  expect(screen.getByText("Archive content")).toBeTruthy();
});
