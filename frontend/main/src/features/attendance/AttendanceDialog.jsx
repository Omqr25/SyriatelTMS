import { useEffect, useMemo, useState } from "react";
import { useTranslation } from "react-i18next";
import Button from "../../components/ui/Button";
import { Field, Input, Select, Textarea } from "../../components/ui/Field";
import GuardedFormModal from "../../components/ui/GuardedFormModal";
import form from "../../components/ui/Form.module.css";
import { isFormDirty } from "../../utils/formEquality";
import { AttendanceError } from "./AttendanceTables";
import useAttendanceData from "./useAttendanceData";
import styles from "./AttendancePage.module.css";

function getInitialValues(action, row) {
  if (action === "recordAbsence") {
    return { trainee: "", reason: "" };
  }
  if (action === "editAbsence") {
    return { reason: row?.reason ?? "" };
  }
  if (action === "requestLeave" || action === "editLeave") {
    return {
      reason: row?.reason ?? "",
      start_date: row?.start_date ?? "",
      end_date: row?.end_date ?? "",
    };
  }
  return {};
}

export default function AttendanceDialog({ dialog, close, submit, busy, bounds }) {
  const { t } = useTranslation("attendance");
  const { action, row } = dialog;
  const participants = useAttendanceData(action === "recordAbsence" ? "absence/eligible-trainees" : null);
  const absence = action === "recordAbsence" || action === "editAbsence";
  const leave = action === "requestLeave" || action === "editLeave";
  const confirmation = !absence && !leave;
  const canRecord = action !== "recordAbsence" || Boolean(participants.result?.data.length);

  const initialValues = useMemo(() => getInitialValues(action, row), [action, row]);
  const [values, setValues] = useState(initialValues);

  useEffect(() => {
    setValues(initialValues);
  }, [initialValues]);

  const dirty = !confirmation && isFormDirty(initialValues, values);

  const updateField = (key, value) => {
    setValues((prev) => ({ ...prev, [key]: value }));
  };

  const onSubmit = (event) => {
    event.preventDefault();
    const fields = { ...values };
    const id = row?.id ?? fields.trainee;
    delete fields.trainee;
    submit(action, id, fields);
  };

  return (
    <GuardedFormModal
      title={t(`action.${action}`)}
      isDirty={dirty}
      isSubmitting={busy}
      onClose={close}
      onDiscard={() => setValues(initialValues)}
    >
      {({ requestClose }) => (
        <form className={form.form} onSubmit={onSubmit}>
          {confirmation && <p>{t(`confirmation.${action}`)}</p>}
          {action === "recordAbsence" && (
            <Field label={t("field.name")}>
              <Select
                name="trainee"
                required
                disabled={!canRecord}
                value={values.trainee ?? ""}
                onChange={(event) => updateField("trainee", event.target.value)}
              >
                <option value="" disabled>{t(participants.pending ? "loading" : canRecord ? "selectTrainee" : "noEligibleTrainees")}</option>
                {participants.result?.data.map((person) => <option key={person.id} value={person.id}>{person.name}</option>)}
              </Select>
            </Field>
          )}
          {participants.error && <AttendanceError reload={participants.reload} />}
          {!confirmation && (
            <Field label={t("field.reason")}>
              <Textarea
                name="reason"
                value={values.reason ?? ""}
                onChange={(event) => updateField("reason", event.target.value)}
                required
                maxLength={action === "editLeave" ? 2000 : 255}
              />
            </Field>
          )}
          {leave && (
            <div className={styles.dates}>
              {["start_date", "end_date"].map((key) => (
                <Field key={key} label={t(`field.${key}`)}>
                  <Input
                    name={key}
                    type="date"
                    value={values[key] ?? ""}
                    onChange={(event) => updateField(key, event.target.value)}
                    min={bounds?.earliest_leave_date}
                    max={bounds?.latest_leave_date}
                    required
                  />
                </Field>
              ))}
            </div>
          )}
          <div className={styles.dialogActions}>
            <Button variant="secondary" disabled={busy} onClick={requestClose}>{t("action.close", { ns: "common" })}</Button>
            <Button type="submit" loading={busy} disabled={!canRecord}>
              {confirmation ? t(`action.${action}`) : t("action.save", { ns: "common" })}
            </Button>
          </div>
        </form>
      )}
    </GuardedFormModal>
  );
}
