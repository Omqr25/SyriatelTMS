import { CalendarCheck, AlertCircle } from "lucide-react"
import { getDahshboard } from "../../Api/Trainee/dashboardApi";
import { useState } from 'react'
export default function DashboardHooks() {
    const [loadingData, setLoadingData] = useState(true);
    const [taskDeadline, setTaskDeadline] = useState([]);
    const [taskStatistics, setTaskStatistics] = useState([]);
    const [openTaskCount, setOpenTaskCount] = useState(null);
    const [error, setError] = useState(false);
    const fetchDashboard = async (signal) => {
        try {
            setLoadingData(true);
            setError(false);
            const response = await getDahshboard({ signal });
            if (signal.aborted) return;
            const dashboardData = response?.data;
            const tasks =
                dashboardData.open_tasks;
            setOpenTaskCount(dashboardData.open_tasks_count);
            setTaskDeadline(Array.isArray(tasks) ? tasks : []);
            setTaskStatistics([
                { label: "completed_tasks_count", value: dashboardData['completed_tasks_count'], icon: CalendarCheck },
                { label: "assigned_tasks_count", value: dashboardData['assigned_tasks_count'], icon: AlertCircle }
            ])
        } catch {
            if (signal.aborted) return;
            setTaskStatistics([]);
            setTaskDeadline([]);
            setOpenTaskCount(null);
            setError(true);
        } finally {
            if (!signal.aborted) setLoadingData(false);
        }
    };

    return {
        loadingData, taskDeadline, taskStatistics, openTaskCount, error, fetchDashboard
    }
}