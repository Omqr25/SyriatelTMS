import { useEffect, useState } from "react";

const zone = "Asia/Damascus";
const day = new Intl.DateTimeFormat("sv-SE", { timeZone: zone });
const clock = new Intl.DateTimeFormat("en-GB", { timeZone: zone, timeStyle: "medium", hourCycle: "h23" });

export function shiftDay(date, days) {
  const value = new Date(date + "T00:00:00Z");
  value.setUTCDate(value.getUTCDate() + days);
  return value.toISOString().slice(0, 10);
}

// Recheck the calendar after sleep as browsers throttle timers in hidden tabs.
export default function usePlanDay() {
  const [today, setToday] = useState(() => day.format(new Date()));
  useEffect(() => {
    let timer;
    function schedule() {
      clearTimeout(timer);
      const now = new Date();
      setToday(day.format(now));
      const [h, m, s] = clock.format(now).split(":").map(Number);
      timer = setTimeout(schedule, (86400 - h * 3600 - m * 60 - s) * 1000 - now.getMilliseconds());
    }
    schedule();
    document.addEventListener("visibilitychange", schedule);
    window.addEventListener("pageshow", schedule);
    return () => {
      clearTimeout(timer);
      document.removeEventListener("visibilitychange", schedule);
      window.removeEventListener("pageshow", schedule);
    };
  }, []);
  return today;
}

// A supervisor may have changed the schedule while the trainee was away.
export function usePlanRefresh() {
  const today = usePlanDay();
  const [revision, setRevision] = useState(0);
  useEffect(() => {
    function resume(event) {
      if (!document.hidden && (event.type === "visibilitychange" || event.persisted)) {
        setRevision(value => value + 1);
      }
    }
    document.addEventListener("visibilitychange", resume);
    window.addEventListener("pageshow", resume);
    return () => {
      document.removeEventListener("visibilitychange", resume);
      window.removeEventListener("pageshow", resume);
    };
  }, []);
  return `${today}-${revision}`;
}
