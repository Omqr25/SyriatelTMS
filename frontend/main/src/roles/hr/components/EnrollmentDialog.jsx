import { useEffect, useState } from "react";
import { useTranslation } from "react-i18next";
import { toast } from "react-toastify";
import { activeTraineeAccountApi, getPlacement, updatePlacement } from "../../../Api/HrApi/traineesApi";
import Button from "../../../components/ui/Button";
import { Field, Select } from "../../../components/ui/Field";
import Modal from "../../../components/ui/Modal";
import styles from "./ApplicantDetailsModal.module.css";

export default function EnrollmentDialog({ applicant, onClose, onSaved }) {
  const { t, i18n } = useTranslation("hr");
  const editing = applicant.status === "active";
  const [options, setOptions] = useState(null);
  const [position, setPosition] = useState("");
  const [seat, setSeat] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [revision, setRevision] = useState(0);

  useEffect(() => {
    const request = new AbortController();
    setOptions(null);
    setError("");
    setPosition("");
    setSeat("");
    getPlacement(applicant.id, request.signal).then((data) => {
      if (request.signal.aborted) return;
      setPosition(data.position_id ?? "");
      setSeat(data.reserved_position_id ?? "");
      setOptions(data);
    }).catch(() => {
      if (!request.signal.aborted) setError(t("enrollment.unavailable"));
    });
    return () => request.abort();
  }, [applicant.id, revision, t]);

  async function submit() {
    if (busy) return;
    setBusy(true);
    const choices = { position_id: Number(position) || null, reserved_position_id: Number(seat) || null };
    try {
      if (editing) await updatePlacement(applicant.id, { ...choices, version: options.version });
      else await activeTraineeAccountApi(applicant.id, i18n.language, choices);
      toast.success(t(editing ? "enrollment.saved" : "interviews.toast.activated"));
      onSaved();
    } catch (failure) {
      setError(failure.response?.data?.message || t("enrollment.failed"));
      setBusy(false);
    }
  }

  return (
    <Modal title={t(editing ? "enrollment.manage" : "interviews.activateAccount")} onClose={() => !busy && onClose()}
      footer={<>
        <Button variant="secondary" disabled={busy} onClick={onClose}>{t("common:action.cancel")}</Button>
        <Button loading={busy} disabled={editing && !options} onClick={submit}>
          {t(editing ? "common:action.save" : seat ? "enrollment.activateReserve" : "interviews.activateAccount")}
        </Button>
      </>}>
      <div className={styles.supplement}>
        <strong><bdi>{applicant.full_name || applicant.name}</bdi></strong>
        <p>{t("enrollment.hint")}</p>
        {error && <div role="alert" className={styles.missingRow}>
          {error}
          <Button size="sm" variant="secondary" disabled={busy} onClick={() => setRevision(revision + 1)}>{t("matching:retry")}</Button>
        </div>}
        {!options && !error && <p role="status">{t("matching:loading")}</p>}
        {options && <>
          <Field label={t("enrollment.position")}>
            <Select value={position} disabled={busy} onChange={(e) => setPosition(e.target.value)}>
              <option value="">{t("enrollment.none")}</option>
              {options.positions.map((p) => <option key={p.id} value={p.id}>{p.title} · #{p.id}</option>)}
            </Select>
          </Field>
          <Field label={t("enrollment.seat")}>
            <Select value={seat} disabled={busy} onChange={(e) => setSeat(e.target.value)}>
              <option value="">{t("enrollment.noSeat")}</option>
              {options.positions.map((p) => (
                <option key={p.id} value={p.id} disabled={p.remaining <= 0 && p.id !== options.reserved_position_id}>
                  {p.title} · #{p.id} · {t("enrollment.remaining", { total: p.remaining })}
                </option>
              ))}
            </Select>
          </Field>
          {options.reserved_position_id && !seat && <p role="status">{t("enrollment.release")}</p>}
        </>}
      </div>
    </Modal>
  );
}
