import layout from "../../../components/layout/PageLayout.module.css";
import {
  Building2,
  CalendarCheck,
  Clock,
  GraduationCap,
  Users,
  Workflow,
} from "lucide-react";
import { useTranslation } from "react-i18next";
import { Link } from "react-router-dom";
import Card from "../../../components/ui/Card";
import Button from "../../../components/ui/Button";
import StatusBadge from "../components/StatusBadge";
import styles from "./DashboardPage.module.css";
import { useEffect, useState } from "react";
import { getDashboardDataApi } from "../../../Api/HrApi/hrApi";
import Loading from "../../../components/ui/Loading";
export default function DashboardPage() {

  const { t } = useTranslation("hr");

  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(false);
  const [Data, setData] = useState({});

  const getDashboardData = async () => {
    setLoading(true);
    setError(false);
    try {
      const data = await getDashboardDataApi();
      // console.log(data);
      setData(data.data);
    } catch (error) {
      console.error(error);
      setError(true);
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
    ) : error ? (
      <Card>
        <p role="alert">{t("dashboard.loadError")}</p>
        <Button onClick={getDashboardData}>{t("dashboard.retry")}</Button>
      </Card>
    ) : (
      <>
        <div className={layout.metricGrid}>
          <Card as={Link} to="/hr/applicants?tab=list" className={`${styles.stat} ${layout.metricLink}`}>
            <div>
              <p className={styles.statLabel}>{t("dashboard.currentApplicants")}</p>
              <p className={styles.statValue}>
                {Data?.statistics?.total_applicants}
              </p>
            </div>
            <span className={styles.statIcon}>
              <Users size={22} />
            </span>
          </Card>

          <Card as={Link} to="/hr/trainees?tab=list" className={`${styles.stat} ${layout.metricLink}`}>
            <div>
              <p className={styles.statLabel}>{t("dashboard.activeTrainees")}</p>
              <p className={styles.statValue}>{Data?.statistics?.trainees}</p>
            </div>
            <span className={styles.statIcon}>
              <GraduationCap size={22} />
            </span>
          </Card>

          <Card as={Link} to="/hr/admissions?tab=interviews" className={`${styles.stat} ${layout.metricLink}`}>
            <div>
              <p className={styles.statLabel}>{t("dashboard.upcomingInterviews")}</p>
              <p className={styles.statValue}>{Data?.statistics?.interviews}</p>
            </div>
            <span className={styles.statIcon}>
              <CalendarCheck size={22} />
            </span>
          </Card>

          <Card as={Link} to="/hr/organization?tab=departments" className={`${styles.stat} ${layout.metricLink}`}>
            <div>
              <p className={styles.statLabel}>{t("nav.departments")}</p>
              <p className={styles.statValue}>{Data?.statistics?.departments}</p>
            </div>
            <span className={styles.statIcon}>
              <Building2 size={22} />
            </span>
          </Card>
        </div>

        <Link className={styles.placementsLink} to="/hr/placements">
          <Workflow size={18} /> {t("matching:nav")}
        </Link>

        <div className={styles.columns}>
          <Card>
            <h2 className={styles.heading}>
              <Clock size={18} /> {t("dashboard.latestApplicants")}
            </h2>
            <ul className={styles.list}>
              {Data?.recent_applicants?.map((a) => (
                <li key={a.id} className={styles.item}>
                  <div>
                    <p className={styles.itemTitle}>{a.name}</p>
                    {/* <p className={styles.itemSub}>{t(`major.${a.major}`, { ns: 'common' })} · {t(`city.${a.city}`, { ns: 'common' })}</p> */}
                    <p className={styles.itemSub}>{a.application_date} </p>
                  </div>
                  <StatusBadge status={a.status} />
                </li>
              ))}
              {Data?.recent_applicants?.length === 0 && (
                <li className={styles.empty}>{t("dashboard.noApplicants")}</li>
              )}
            </ul>
          </Card>

          <Card>
            <h2 className={styles.heading}>
              <CalendarCheck size={18} /> {t("dashboard.upcomingInterviews")}
            </h2>
            <ul className={styles.list}>
              {Data?.upcoming_interviews?.map((i) => (
                <li key={i.id} className={styles.item}>
                  <div>
                    <p className={styles.itemTitle}>{i.applicant_name}</p>
                    <p className={styles.itemSub}>
                      {t("dashboard.supervisorLine", { name: i.supervisor })}
                    </p>
                  </div>
                  <div className={styles.when}>
                    <p>{i.date}</p>
                    <p className={styles.itemSub}>{i.time}</p>
                  </div>
                </li>
              ))}
              {Data?.upcoming_interviews?.length === 0 && (
                <li className={styles.empty}>{t("dashboard.noUpcoming")}</li>
              )}
            </ul>
          </Card>
        </div>
      </>
    )}
  </div>;
}
