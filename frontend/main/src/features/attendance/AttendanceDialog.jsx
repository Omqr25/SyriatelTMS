import { useEffect, useId, useMemo, useState } from "react";
import { useTranslation } from "react-i18next";
import Button from "../../components/ui/Button";
import { Field, Input, Select, Textarea } from "../../components/ui/Field";
import GuardedFormModal from "../../components/ui/GuardedFormModal";
import form from "../../components/ui/Form.module.css";
import { isFormDirty } from "../../utils/formEquality";
import { AttendanceError } from "./AttendanceTables";
import useAttendanceData from "./useAttendanceData";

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
  const formId = useId();
  const { action, row } = dialog;
  const participants = useAttendanceData(action === "recordAbsence" ? "absence/eligible-trainees" : null);
  const absence = action === "recordAbsence" || action === "editAbsence";
  const leave = action === "requestLeave" || action === "editLeave";
  const reasonLimit = leave ? 2000 : 255;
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
      size={confirmation ? "small" : "medium"}
      footer={({ requestClose }) => (
        <>
          <Button variant="secondary" disabled={busy} onClick={requestClose}>{t("common:action.cancel")}</Button>
          <Button type="submit" form={formId} loading={busy} disabled={!canRecord}>
            {confirmation ? t(`action.${action}`) : t("action.save", { ns: "common" })}
          </Button>
        </>
      )}
      isDirty={dirty}
      isSubmitting={busy}
      onClose={close}
      onDiscard={() => setValues(initialValues)}
    >
      <form id={formId} className={form.form} onSubmit={onSubmit}>
        {confirmation && <p>{t(`confirmation.${action}`)}</p>}
        {action === "recordAbsence" && (
          <Field localizeValidation label={t("field.name")}>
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
          <Field localizeValidation label={t("field.reason")}
            help={leave ? t("common:formValidation.tooLong", { limit: reasonLimit }) : undefined}>
            <Textarea
              name="reason"
              value={values.reason ?? ""}
              onChange={(event) => updateField("reason", event.target.value)}
              required
              maxLength={reasonLimit}
            />
          </Field>
        )}
        {leave && (
          <div className={form.row}>
            {["start_date", "end_date"].map((key) => (
              <Field key={key} localizeValidation label={t(`field.${key}`)}>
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
      </form>
    </GuardedFormModal>
  );
}
