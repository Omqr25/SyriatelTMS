import { Navigate, Route, Routes, useLocation } from 'react-router-dom';
import { ChartNoAxesCombined } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import AppShell from '../components/layout/AppShell';
import Card from '../components/ui/Card';
import Loading from '../components/ui/Loading';
import { useAuth } from '../context/AuthContext';
import LoginPage from '../features/auth/LoginPage';
import PasswordRecoveryPage from '../features/auth/PasswordRecoveryPage';
import { roleEntryPath } from '../features/auth/auth.utils';
import { isTraineeSurveyDetailPath, traineeSurveysPath } from '../features/surveys/surveyPresentation';
import { roleRegistry } from '../roles';
import DashboardPage, { useAnalyticsReport } from '../roles/hr/pages/DashboardPage';

const executiveModule = {
  basePath: '/executive', analyticsOnly: true,
  nav: [{ path: 'dashboard', icon: ChartNoAxesCombined, labelKey: 'analytics:executive' }],
};

function RequireExecutive() {
  const { user } = useAuth();
  const { t } = useTranslation('analytics');
  const destination = roleEntryPath(roleRegistry[user?.roles?.[0]]?.basePath, user);
  const unrestricted = user && !user.must_change_password && !user.survey_only;
  const access = useAnalyticsReport(unrestricted ? 'dashboard/executive/access' : null);
  if (!user) return <Navigate to="/login" replace />;
  if (!unrestricted) return <Navigate to={destination ?? '/login'} replace />;
  if (access.error || access.data?.allowed === false) return <Card role="alert">{t('executiveUnavailable')}</Card>;
  return access.data?.allowed ? <AppShell module={executiveModule} /> : <Loading />;
}

/** يمنع الوصول إلا لمن يملك الدور المطلوب */
function RequireRole({ role, children }) {
  const { user } = useAuth();
  const { pathname } = useLocation();
  const isSurvey = isTraineeSurveyDetailPath(pathname);
  if (!user) return <Navigate to="/login" state={isSurvey ? { surveyReturn: pathname } : undefined} replace />;
  const destination = roleEntryPath(roleRegistry[user.roles[0]]?.basePath, user);
  if (user.roles[0] !== role) return <Navigate to={destination ?? '/login'} replace />;
  if (role === 'TRAINEE' && user.survey_only === true && !isSurvey && pathname.replace(/\/$/, '') !== traineeSurveysPath) {
    return <Navigate to={traineeSurveysPath} replace />;
  }
  if (user.must_change_password === true && pathname !== destination) return <Navigate to={destination} replace />;
  return children;
}

function HomeRedirect() {
  const { user } = useAuth();
  const target = roleEntryPath(roleRegistry[user?.roles?.[0]]?.basePath, user);
  return <Navigate to={target ?? '/login'} replace />;
}

export default function AppRouter() {
  return (
    <Routes>
      <Route path="/login" element={<LoginPage />} />
      <Route path="/forgot-password" element={<PasswordRecoveryPage key="forgot" />} />
      <Route path="/reset-password" element={<PasswordRecoveryPage key="reset" reset />} />
      <Route path="/executive" element={<RequireExecutive />}>
        <Route index element={<Navigate to="dashboard" replace />} />
        <Route path="dashboard" element={<DashboardPage executiveOnly />} />
      </Route>

      {Object.values(roleRegistry).map((module) => (
        <Route
          key={module.role}
          path={module.basePath}
          element={
            <RequireRole role={module.role}>
              <AppShell module={module} />
            </RequireRole>
          }
        >

          <Route index element={<Navigate to={module.nav[0].path} replace />} />
          {[...module.nav, ...(module.accountNav ?? [])].map(({ path, Component }) => (
            <Route key={path} path={path} element={<Component />} />

          ))}

          {(module.extraRoutes || []).map(({ path, Component }) => (
            <Route
              key={path}
              path={path}
              element={<Component />}
            />
          ))}
        </Route>
      ))}

      <Route path="*" element={<HomeRedirect />} />
    </Routes>
  );
}
