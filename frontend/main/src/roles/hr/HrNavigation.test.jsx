import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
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
vi.mock("./pages/DashboardPage", () => ({ default: () => <p>Dashboard content</p> }));
vi.mock("./pages/ApplicantsPage", () => ({ default: () => <p>Applicant list content</p> }));
vi.mock("./pages/MatchingPlacementsPage", () => ({ default: () => <p>Matching content</p> }));
vi.mock("./pages/EnglishScoreImportsPage", () => ({ default: () => <p>Imports content</p> }));
vi.mock("./pages/AssignedRequestsPage", () => ({ default: () => <p>Assigned content</p> }));
vi.mock("./pages/InterviewsPage", () => ({ default: () => <p>Interview content</p> }));
vi.mock("./pages/TraineesPage", () => ({ default: () => <p>Trainee list content</p> }));
vi.mock("./pages/EvaluationsPage", () => ({ default: () => <p>Evaluation content</p> }));
vi.mock("../../features/attendance/AttendancePage", async (original) => ({ ...await original(), HrAttendancePage: () => <p>Attendance content</p> }));
vi.mock("./pages/AnnouncementsPage", () => ({ default: () => <p>Announcements content</p> }));
vi.mock("./pages/GalleryPage", () => ({ default: () => <p>Gallery content</p> }));
vi.mock("./pages/SupervisorsPage", () => ({ default: () => <p>Supervisors content</p> }));
vi.mock("./pages/DepartmentsPage", () => ({ default: () => <p>Departments content</p> }));
vi.mock("./pages/Registration", () => ({ default: () => <p>Registration content</p> }));
vi.mock("./pages/ReportsPage", () => ({ default: () => <p>Reports content</p> }));
vi.mock("../../features/certificates/CertificatesPage", async (original) => ({ ...await original(), HrCertificatesPage: () => <p>Certificates content</p> }));

afterEach(() => {
  cleanup();
  vi.resetAllMocks();
});

const sidebar = [
  ["Dashboard", "لوحة التحكم", "dashboard", []],
  ["Applicants", "المتقدمون", "applicants", [
    ["Applicant List", "قائمة المتقدمين", "Applicant list"],
    ["Vacancy Matching", "مطابقة الشواغر", "Matching"],
    ["Import English Scores", "استيراد درجات الإنجليزية", "Imports"],
  ]],
  ["Admissions", "إجراءات القبول", "admissions", [
    ["Assigned Applications", "الطلبات المسندة", "Assigned"],
    ["Interviews", "المقابلات", "Interview"],
  ]],
  ["Trainees", "المتدربون", "trainees", [
    ["Trainee List", "قائمة المتدربين", "Trainee list"],
    ["Evaluations", "التقييمات", "Evaluation"],
    ["Absences & Leaves", "الغياب والإجازات", "Attendance"],
  ]],
  ["Content", "المحتوى", "content", [
    ["Announcements", "الإعلانات", "Announcements"], ["Photo Gallery", "معرض الصور", "Gallery"],
  ]],
  ["Organizational Structure", "الهيكل التنظيمي", "organization", [
    ["Supervisors", "المشرفون", "Supervisors"], ["Departments", "الأقسام", "Departments"],
  ]],
  ["Training Programs", "البرامج التدريبية", "training-programs", [], "Registration"],
  ["Reports", "التقارير", "reports", []],
  ["Certificates", "الشهادات", "certificates", []],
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

it("restores selected tabs on Back, Forward and direct reload", async () => {
  getUnreadCount.mockResolvedValue(0);
  const page = await open("/hr/applicants");
  fireEvent.keyDown(screen.getByRole("tab", { name: "Applicant List" }), { key: "ArrowRight" });
  expect(screen.getByRole("tab", { name: "Vacancy Matching" }).getAttribute("aria-selected")).toBe("true");
  fireEvent.click(screen.getByRole("tab", { name: "Import English Scores" }));
  fireEvent.click(screen.getByRole("button", { name: "Browser Back" }));
  expect(screen.getByText("Matching content")).toBeTruthy();
  fireEvent.click(screen.getByRole("button", { name: "Browser Forward" }));
  expect(screen.getByText("Imports content")).toBeTruthy();
  const url = screen.getByTestId("location").textContent;
  page.unmount();
  await open(url);
  expect(screen.getByText("Imports content")).toBeTruthy();
});

it.each([
  ["placements?program=5&run=91&tab=positions#record", "applicants", "matching", { program: "5", run: "91", section: "positions" }, "#record"],
  ["english-score-imports?batch=8", "applicants", "english-scores", { batch: "8" }],
  ["assigned-requests?schedule=42", "admissions", "assigned", { schedule: "42" }],
  ["interviews?feedback=21", "admissions", "interviews", { feedback: "21" }],
  ["evaluations?record=33", "trainees", "evaluations", { record: "33" }],
  ["attendance?tab=leave&trainee=42&date=2026-11-25", "trainees", "attendance", { trainee: "42", date: "2026-11-25", record_type: "leave" }],
  ["announcements", "content", "announcements", {}],
  ["gallery", "content", "gallery", {}],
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

it("opens the inbox from the bell, keeps the unread badge and follows a notification to its record tab", async () => {
  const notice = { id: 1, title: "Interview feedback ready", type: "interview_evaluated", metadata: { interview_id: 21 }, read: false };
  const packet = (read) => ({ data: [{ ...notice, read }], meta: { total: 1, current_page: 1, last_page: 1 } });
  getUnreadCount.mockResolvedValue(1);
  getInbox.mockResolvedValue(packet(false));
  markNotificationRead.mockImplementation(async () => {
    getInbox.mockResolvedValue(packet(true));
    getUnreadCount.mockResolvedValue(0);
  });
  await open("/hr/dashboard");
  const bell = await screen.findByRole("link", { name: /1 unread/i });
  expect(bell.getAttribute("href")).toBe("/hr/notification");
  expect(bell.textContent).toBe("1");
  fireEvent.click(bell);
  await screen.findByText(notice.title);
  expect(screen.getByRole("heading", { name: "Notifications", level: 2 })).toBeTruthy();
  expect(within(screen.getByRole("navigation")).queryByRole("link", { name: "Notifications" })).toBeNull();
  fireEvent.click(screen.getByRole("button", { name: "Mark as read" }));
  expect(markNotificationRead).toHaveBeenCalledWith(1);
  await screen.findByRole("link", { name: /0 unread/i });
  expect(screen.queryByRole("button", { name: "Mark as read" })).toBeNull();
  fireEvent.click(screen.getByRole("link", { name: "View details" }));
  expect(screen.getByText("Interview content")).toBeTruthy();
  expect(screen.getByTestId("location").textContent).toBe("/hr/admissions?feedback=21&tab=interviews");
});
