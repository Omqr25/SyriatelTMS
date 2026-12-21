import { useEffect, useRef, useState } from "react";
import { useTranslation } from "react-i18next";
import { toast } from "react-toastify";

export default function useAnnouncements(loadAnnouncements, publishAnnouncement, revision = 0) {
  const { t } = useTranslation("hr");
  const [announcements, setAnnouncements] = useState([]);
  const [sendingContext, setSendingContext] = useState(null);
  const [loading, setLoading] = useState(true);
  const [loadingCreate, setLoadingCreate] = useState(false);
  const pending = useRef(false);
  const initialLoad = useRef(true);

  useEffect(() => {
    let active = true;
    loadAnnouncements().then(({ data, sending_context }) => {
      if (active) {
        setAnnouncements(data);
        setSendingContext(sending_context ?? null);
      }
    }).catch((error) => {
      if (active && initialLoad.current) toast.error(error.response?.data?.message || error.message);
    }).finally(() => {
      if (active) {
        initialLoad.current = false;
        setLoading(false);
      }
    });
    return () => { active = false; };
  }, [loadAnnouncements, revision]);

  async function mutateAnnouncement(request, updateList, successMessage) {
    if (pending.current) return false;
    pending.current = true;
    setLoadingCreate(true);
    try {
      const { data } = await request();
      setAnnouncements((items) => updateList(items, data));
      toast.success(successMessage);
      return true;
    } catch (error) {
      toast.error(error.response?.data?.message || error.message);
      return false;
    } finally {
      pending.current = false;
      setLoadingCreate(false);
    }
  }

  function sendAnnouncement(body) {
    return mutateAnnouncement(
      () => publishAnnouncement(body),
      (items, created) => [created, ...items.filter((item) => item.id !== created.id)],
      t("announcements.toast.sent"),
    );
  }

  return { announcements, sendingContext, loading, loadingCreate, sendAnnouncement, mutateAnnouncement };
}
