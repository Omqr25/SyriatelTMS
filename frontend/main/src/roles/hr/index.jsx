import HistoricalRecordsPage from "./workspace/HistoricalRecordsPage";
import { ProgramWorkspace } from "./workspace/ProgramWorkspace";
import { HrAttendancePage } from "../../features/attendance/AttendancePage";
import { HrCertificatesPage, certificateTabs } from "../../features/certificates/CertificatesPage";
import { accountRoutes } from "../../features/account/accountRoutes";
import {
  Building2, FileText, GraduationCap, LayoutDashboard, ListChecks, Megaphone, Users, BookLock,
} from "lucide-react";
import HrTabbedPage, { LegacyHrRoute } from "./components/HrTabbedPage";
import HrSurveysPage from "../../features/surveys/hr/HrSurveysPage";
import AnnouncementsPage from "./pages/AnnouncementsPage";
import ApplicantsPage from "./pages/ApplicantsPage";
import EnglishScoreImportsPage from "./pages/EnglishScoreImportsPage";
import AssignedRequestsPage from "./pages/AssignedRequestsPage";
import { hrTabTarget } from "./components/HrTabs";
import DashboardPage, { dashboardTabs } from "./pages/DashboardPage";
import MatchingPlacementsPage from "./pages/MatchingPlacementsPage";
import DepartmentsPage from "./pages/DepartmentsPage";
import GalleryPage from "./pages/GalleryPage";
import InterviewsPage from "./pages/InterviewsPage";
import ReportsPage from "./pages/ReportsPage";
import SupervisorsPage from "./pages/SupervisorsPage";
import TraineesPage from "./pages/TraineesPage";
import Registration from "./pages/Registration";
import EvaluationsPage from "./pages/EvaluationsPage";
import NotificationsPage from "../../components/notification/NotificationsPage";
import ProfilePage from "./pages/ProfilePage";

const applicantsTabs = [
  { id: "list", label: "navigation.applicantList", Component: ApplicantsPage, listLayout: true, current: true },
  { id: "matching", label: "navigation.matching", Component: MatchingPlacementsPage, listLayout: true },
  { id: "english-scores", label: "navigation.englishScores", Component: EnglishScoreImportsPage, current: true },
];
const admissionsTabs = [
  { id: "assigned", label: "navigation.assigned", Component: AssignedRequestsPage, listLayout: true, current: true },
  { id: "interviews", label: "nav.interviews", Component: InterviewsPage, listLayout: true, current: true },
];
const traineesTabs = [
  { id: "list", label: "navigation.traineeList", Component: TraineesPage, listLayout: true, current: true },
  { id: "evaluations", label: "nav.evaluations", Component: EvaluationsPage, listLayout: true, current: true },
  { id: "attendance", label: "navigation.attendance", Component: HrAttendancePage, current: true },
];
const contentTabs = [
  { id: "announcements", label: "nav.announcements", Component: AnnouncementsPage, listLayout: true, current: true },
  { id: "gallery", label: "navigation.photoGallery", Component: GalleryPage, listLayout: true },
  { id: "surveys", label: "navigation.surveys", Component: HrSurveysPage, listLayout: true, current: true },
];
const organizationTabs = [
  { id: "departments", label: "nav.departments", Component: DepartmentsPage, listLayout: true },
  { id: "supervisors", label: "nav.supervisors", Component: SupervisorsPage, listLayout: true },
];

const legacyRoutes = [
  ["placements", "applicants", "matching", "matching"],
  ["english-score-imports", "applicants", "english-scores"],
  ["assigned-requests", "admissions", "assigned"],
  ["interviews", "admissions", "interviews"],
  ["evaluations", "trainees", "evaluations"],
  ["attendance", "trainees", "attendance", "attendance"],
  ["announcements", "content", "announcements"],
  ["gallery", "content", "gallery"],
  ["surveys", "content", "surveys"],
  ["supervisors", "organization", "supervisors"],
  ["departments", "organization", "departments"],
  ["registration", "training-programs"],
];

export const hrModule = {
  role: "HR",
  basePath: "/hr",
  tabTarget: hrTabTarget,
  nav: [
    { path: "dashboard", tabs: dashboardTabs, icon: LayoutDashboard, labelKey: "hr:nav.dashboard", Component: DashboardPage },
    { path: "applicants", tabs: applicantsTabs, icon: Users, labelKey: "hr:navigation.applicants",
      Component: () => <HrTabbedPage title="navigation.applicants" tabs={applicantsTabs} /> },
    { path: "admissions", tabs: admissionsTabs, icon: ListChecks, labelKey: "hr:navigation.admissions",
      Component: () => <HrTabbedPage title="navigation.admissions" tabs={admissionsTabs} /> },
    { path: "trainees", tabs: traineesTabs, icon: GraduationCap, labelKey: "hr:navigation.trainees",
      Component: () => <HrTabbedPage title="navigation.trainees" tabs={traineesTabs} /> },
    { path: "content", tabs: contentTabs, icon: Megaphone, labelKey: "hr:navigation.content",
      Component: () => <HrTabbedPage title="navigation.content" tabs={contentTabs} /> },
    { path: "organization", tabs: organizationTabs, icon: Building2, labelKey: "hr:navigation.organization",
      Component: () => <HrTabbedPage title="navigation.organization" tabs={organizationTabs} /> },
    { path: "training-programs", icon: BookLock, labelKey: "hr:navigation.trainingPrograms", Component: Registration },
    { path: "reports", icon: FileText, labelKey: "hr:nav.reports", Component: () => <ProgramWorkspace><ReportsPage /></ProgramWorkspace> },
    { path: "certificates", tabs: certificateTabs, icon: FileText, labelKey: "certificates:title", Component: HrCertificatesPage },
  ],
  accountNav: accountRoutes(ProfilePage),
  extraRoutes: [
    { path: "historical-records/:programId", labelKey: "hr:historicalRecords.title", Component: HistoricalRecordsPage },
    { path: "notification", labelKey: "hr:notificationsPage.title", Component: NotificationsPage },
    ...legacyRoutes.map(([path, parent, tab, legacy]) => ({
      path,
      Component: () => <LegacyHrRoute path={parent} tab={tab} legacy={legacy} />,
    })),
  ],
};
