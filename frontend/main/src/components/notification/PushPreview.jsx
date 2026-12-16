import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { useTranslation } from "react-i18next";
import { getInbox } from "../../Api/notificationApi";
import { useAuth } from "../../context/AuthContext";

export default function PushPreview({ push, role, closeToast }) {
  const { t } = useTranslation("hr");
  const { user } = useAuth();
  const [item, setItem] = useState(null);
  const id = push.notification_id;
  const current = user?.sub != null && String(user.sub) === String(push.recipient_id);

  useEffect(() => {
    if (!current) {
      closeToast();
      return;
    }
    const controller = new AbortController();
    getInbox(1, controller.signal, { notificationId: id }).then(({ data }) => {
      if (!controller.signal.aborted) setItem(data.find(row => String(row.id) === String(id)));
    }).catch(() => {}); // Keep the inbox link usable when the preview is unavailable.
    return () => controller.abort();
  }, [current, id, closeToast]);

  if (!current) return null;
  const inbox = `/${role.toLowerCase()}/notification`;
  const path = push.inbox_path;
  const target = path === `${inbox}/${id}`
    || (role === "TRAINEE" && /^\/trainee\/surveys\/[1-9]\d*$/.test(path)) ? path : inbox;

  return (
    <Link to={target} onClick={() => closeToast()}>
      <strong dir="auto">{item?.title || t("notificationsPage.newNotification")}</strong>
      <span dir="auto">{item?.description || t("notificationsPage.title")}</span>
    </Link>
  );
}
