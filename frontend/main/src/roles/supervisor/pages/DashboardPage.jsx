import layout from "../../../components/layout/PageLayout.module.css";
import { Link } from "react-router-dom";
import {
  ClipboardList,
  GraduationCap,
} from "lucide-react";
import { useTranslation } from "react-i18next";
import Card from "../../../components/ui/Card";

import styles from "./DashboardPage.module.css";

import { useEffect, useState } from "react";

import Button from "../../../components/ui/Button";
import Loading from "../../../components/ui/Loading";
import { getDashboardDataSupervisorApi } from "../../../Api/SupervisorApi/supervisorApi";
export default function DashboardPage() {
  const { t } = useTranslation("hr");

  const [loading, setLoading] = useState(true);
  const [Data, setData] = useState(null);
  const [error, setError] = useState(false);
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    let controller;
    let pending = false;
    async function refresh() {
      if (pending || document.visibilityState === "hidden") return;
      pending = true;
      controller = new AbortController();
      setError(false);
      try {
        const response = await getDashboardDataSupervisorApi(controller.signal);
        if (!controller.signal.aborted) setData(response.data);
      } catch {
        if (!controller.signal.aborted) setError(true);
      } finally {
        if (!controller.signal.aborted) {
          setLoading(false);
          pending = false;
        }
      }
    }
    refresh();
    window.addEventListener("focus", refresh);
    document.addEventListener("visibilitychange", refresh);
    return () => {
      controller?.abort();
      window.removeEventListener("focus", refresh);
      document.removeEventListener("visibilitychange", refresh);
    };
  }, [attempt]);

  return <div className={`${layout.stack} ${layout.sections}`} data-page-scroll="">
    {error ? (
      <Card role="alert">
        <p>{t("common:toast.error")}</p>
        <Button onClick={() => { setLoading(true); setAttempt((value) => value + 1); }}>{t("dashboard.retry")}</Button>
      </Card>
    ) : loading ? (
      <Loading />
    ) : (
      <>
        <div className={layout.metricGrid}>
          <Card as={Link} to="/supervisor/programs" className={`${styles.stat} ${layout.metricLink}`}>
            <div>
              <p className={styles.statLabel}>{t("nav.tasks")}</p>
              <p className={styles.statValue}>{Data?.tasks_count}</p>
            </div>
            <span className={styles.statIcon}>
              <ClipboardList size={22} />
            </span>
          </Card>

          <Card as={Link} to="/supervisor/trainees" className={`${styles.stat} ${layout.metricLink}`}>
            <div>
              <p className={styles.statLabel}>{t("nav.trainees")}</p>
              <p className={styles.statValue}>{Data?.trainees_count}</p>
            </div>
            <span className={styles.statIcon}>
              <GraduationCap size={22} />
            </span>
          </Card>
        </div>
      </>
    )}
  </div>;
}
