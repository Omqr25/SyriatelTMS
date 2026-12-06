import StatCard from "../../../components/ui/StatCard";
import cardStyles from "../../../components/ui/Card.module.css";
import layout from "../../../components/layout/PageLayout.module.css";
import { Link } from "react-router-dom";
import {
  ClipboardList,
  GraduationCap,
} from "lucide-react";
import { useTranslation } from "react-i18next";


import { useEffect, useState } from "react";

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
      // console.log(data);
      setData(data.data);
    } catch (error) {
      console.log(error);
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
        <div className={`${cardStyles.grid} ${cardStyles.stats} ${cardStyles.twoColumns}`}>
          <StatCard as={Link} interactive to="/supervisor/programs"
            label={t("nav.tasks")} value={Data?.tasks_count} icon={ClipboardList} />

          <StatCard as={Link} interactive to="/supervisor/trainees"
            label={t("nav.trainees")} value={Data?.trainees_count} icon={GraduationCap} />
        </div>
      </>
    )}
  </div>;
}
