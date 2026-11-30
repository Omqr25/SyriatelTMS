import { useTranslation } from "react-i18next";
import Badge from "../../../../components/ui/Badge";
import Button from "../../../../components/ui/Button";
import styles from "./MatchingPlacements.module.css";

const STATUS_TONES = { queued: "blue", running: "blue", pending: "blue", completed: "green", failed: "red" };

export function MatchingStatus({ status, namespace = "runStatus" }) {
  const { t } = useTranslation("matching");
  return <Badge tone={STATUS_TONES[status]}>{t([`${namespace}.${status}`, "statusUnknown"])}</Badge>;
}

export function MatchingLoadError({ retry }) {
  const { t } = useTranslation("matching");
  return (
    <div role="alert" className={styles.banner}>
      {t("loadError")}
      <Button size="sm" variant="secondary" onClick={retry}>{t("retry")}</Button>
    </div>
  );
}

export function matchingError(t, failure) {
  const response = failure.response;
  const reason = response?.data?.data?.reason;
  if (reason) return t([`errors.${reason}`, "errors.request"]);

  if ([400, 404, 409, 422].includes(response?.status)) {
    const errors = response.data?.errors ?? response.data?.data?.errors ?? {};
    return Object.values(errors).flat().find((entry) => typeof entry === "string")
      || response.data?.message || t("errors.request");
  }

  return t("errors.request");
}
