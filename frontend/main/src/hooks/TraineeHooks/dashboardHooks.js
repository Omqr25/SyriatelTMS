import { CalendarCheck, AlertCircle } from "lucide-react"
import { getDahshboard } from "../../Api/Trainee/dashboardApi";
import { useState } from 'react'
export default function DashboardHooks() {
    const [loadingData, setLoadingData] = useState(true);
    const [taskDeadline, setTaskDeadline] = useState([]);
    const [taskStatistics, setTaskStatistics] = useState([]);
    const [openTaskCount, setOpenTaskCount] = useState(null);
    const [error, setError] = useState(false);
    const fetchDashboard = async () => {
        try {
            setLoadingData(true);
            setError(false);
            const response = await getDahshboard();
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
            setError(true);
        } finally {
            setLoadingData(false);
        }
    };

    return {
        loadingData, taskDeadline, taskStatistics, openTaskCount, error, fetchDashboard
    }
}