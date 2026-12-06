import StatCard from "../../../../components/ui/StatCard";
import cardStyles from "../../../../components/ui/Card.module.css";
import layout from "../../../../components/layout/PageLayout.module.css";
import { Link } from "react-router-dom";
import { useEffect } from "react";
import {
    CalendarDays,
    Clock,
    ListTodo,
    AlertCircle,
} from "lucide-react";
import { useTranslation } from "react-i18next";
import styles from "./Dashboard.module.css";
import Card, { CardHeader, CardBody, CardIcon } from "../../../../components/ui/Card";
import Loading from "../../../../components/ui/Loading";
import DashboardHooks from "../../../../hooks/TraineeHooks/dashboardHooks";

const formatDeadline = (deadline, language) => {

    const date = new Date(deadline);

    if (Number.isNaN(date.getTime())) return deadline;

    return new Intl.DateTimeFormat(language, {
        day: "numeric",
        month: "short",
        year: "numeric",
    }).format(date);
};

const getPriorityClass = (priority) => {
    switch (String(priority ?? "").toLowerCase()) {
        case "high":
            return styles.priorityHigh;
        case "medium":
            return styles.priorityMedium;
        case "low":
            return styles.priorityLow;
        default:
            return styles.priorityDefault;
    }
};

export default function DashboardPage() {
    const { t, i18n } = useTranslation("trainee");
    const {
        loadingData, taskDeadline, taskStatistics, error, fetchDashboard
    } = DashboardHooks();
    useEffect(() => {
        fetchDashboard();
    console.log(`===========${loadingData}`)

    }, []);
    if (loadingData) return <div data-page-scroll=""><Loading /></div>;

    return (
        <div className={`${layout.stack} ${layout.sections}`} data-page-scroll="">
            <div className={`${cardStyles.grid} ${cardStyles.twoColumns} ${cardStyles.stats}`}>
                    {taskStatistics.map(({ label, value, icon:Icon }) => (
                    <StatCard key={label} as={Link} interactive to="/trainee/training-programs"
                        label={t(`dashboard.${label}`)} value={value} icon={Icon} />
                    ))}
                </div>
                <div className={styles.dashboard}>
            <Card>
                <section className={styles.taskPanel}>
                    <CardHeader titleAs="h2" title={t("dashboard.upcomingTasks")} icon={<CardIcon icon={ListTodo} />}
                        actions={<span className={styles.taskCount}>{taskDeadline.length}</span>}>
                        <p className={styles.panelSubtitle}>{t("dashboard.upcomingTasksHint")}</p>
                    </CardHeader>

                    <CardBody>
                        {error ? (
                            <div className={styles.emptyState}>
                                <AlertCircle size={28} />
                                <p>{t("dashboard.upcomingLoadError")}</p>
                            </div>
                        ) : taskDeadline.length === 0 ? (
                            <div className={styles.emptyState}>
                                <CalendarDays size={30} />
                                <p>{t("dashboard.noUpcomingTasks")}</p>
                                <span>
                                    {t("dashboard.upcomingEmptyHint")}
                                </span>
                            </div>
                        ) : (
                            <ul className={styles.taskList}>
                                {taskDeadline.map((task) => (
                                    <li
                                        key={task.id}
                                        className={styles.taskItem}
                                    >
                                        <CardIcon icon={Clock} tone="neutral" size={38} />

                                        <div className={styles.taskInfo}>
                                            <h3 className={styles.taskName}>
                                                {task.name || t("dashboard.untitledTask")}
                                            </h3>

                                            <div className={styles.taskMeta}>
                                                <span
                                                    className={`${styles.priorityBadge} ${getPriorityClass(task.priority)}`}
                                                >
                                                    {task.priority ? t(`dashboard.priorities.${String(task.priority).toLowerCase()}`, { defaultValue: String(task.priority) }) : t("dashboard.unspecified")}
                                                </span>
                                            </div>
                                        </div>

                                        <div className={styles.deadline}>
                                            <span className={styles.deadlineLabel}>
                                                {t("dashboard.deadline")}
                                            </span>
                                            <span className={styles.deadlineDate}>
                                                {task.deadline ? formatDeadline(task.deadline, i18n.language) : t("dashboard.noDeadline")}
                                            </span>
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </CardBody>
                </section>
            </Card>
        </div>
        </div>
        
    );
}