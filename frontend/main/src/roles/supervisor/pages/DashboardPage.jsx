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

import { toast } from "react-toastify";
import Loading from "../../../components/ui/Loading";
import { getDashboardDataSupervisorApi } from "../../../Api/SupervisorApi/supervisorApi";
export default function DashboardPage() {
  const { t } = useTranslation("hr");

  const [loading, setLoading] = useState(false);
  const [Data, setData] = useState({ tasks_count: 0, trainees_count: 0 });

  const getDashboardData = async () => {
    setLoading(true);
    try {
      const data = await getDashboardDataSupervisorApi();
      setData(data.data);
    } catch {
      toast.error(t("common:toast.error"));
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    getDashboardData();
  }, []);

  return <div className={`${layout.stack} ${layout.sections}`} data-page-scroll="">
    {loading ? (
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
