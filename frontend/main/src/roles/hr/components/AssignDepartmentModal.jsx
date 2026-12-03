import { useTranslation } from "react-i18next";
import Button from "../../../components/ui/Button";
import { Field, Select } from "../../../components/ui/Field";
import GuardedFormModal from "../../../components/ui/GuardedFormModal";
import form from "../../../components/ui/Form.module.css";
import useDepartments from "../../../hooks/HrHooks/useDepartments";
import useSupervisors from "../../../hooks/HrHooks/useSupervisors";
import { useEffect, useMemo, useState } from "react";
import { toast } from "react-toastify";

export default function AssignDepartmentModal({
  applicant,
  onClose,
  assign,
  actionLoading,
}) {
  const { t } = useTranslation("hr");

  const { Departments } = useDepartments();
  const { supervisors, loading } = useSupervisors();
  const initialDepartmentId = Departments.length > 0 ? String(Departments[0].id) : "";
  const [departmentId, setDepartmentId] = useState("");
  const [supervisorId, setSupervisorId] = useState("");
  const effectiveDepartmentId = departmentId !== "" ? departmentId : initialDepartmentId;

  const filteredSupervisors = supervisors.filter(
    (s) => String(s.department?.id) == String(effectiveDepartmentId),
  );

  useEffect(() => {
    if (Departments.length > 0 && departmentId === "") {
      setDepartmentId(String(Departments[0].id));
    }
  }, [Departments, departmentId]);

  const initialValues = useMemo(
    () => ({ departmentId: initialDepartmentId, supervisorId: "" }),
    [initialDepartmentId],
  );
  const currentValues = useMemo(
    () => ({ departmentId: effectiveDepartmentId, supervisorId }),
    [effectiveDepartmentId, supervisorId],
  );

  const handleSubmit = async (e, forceClose) => {
    e.preventDefault();
    try {
      const data = await assign(applicant.id, supervisorId);
      if (!data) return;
      toast.success(t("applicants.toast.assigned"));
      forceClose();
    } catch (error) {
      toast.error(error.response?.data?.message || error.message);
    }
  };

  return (
    <GuardedFormModal
      title={t("applicants.assignTitle", { name: applicant.full_name })}
      initialValues={initialValues}
      currentValues={currentValues}
      isSubmitting={actionLoading}
      onClose={onClose}
      onDiscard={() => {
        setDepartmentId(initialDepartmentId);
        setSupervisorId("");
      }}
    >
      {({ forceClose }) => (
        <form className={form.form} onSubmit={(e) => handleSubmit(e, forceClose)}>
          <Field label={t("applicants.chooseDept")}>
            <Select
              onChange={(e) => {
                setDepartmentId(e.target.value);
                setSupervisorId("");
              }}
              name="departmentId"
              required
              value={effectiveDepartmentId}
            >
              {Departments.map((d) => (
                <option key={d.id} value={d.id}>
                  {d.name}-{d.location}
                </option>
              ))}
            </Select>
          </Field>
          <Field label={t("applicants.chooseSupervisor")}>
            <Select
              name="supervisorId"
              required
              value={supervisorId}
              onChange={(e) => setSupervisorId(e.target.value)}
            >
              <option value="">
                {!effectiveDepartmentId
                  ? t("applicants.chooseDepartment")
                  : loading
                    ? t("applicants.loadingSupervisors")
                    : filteredSupervisors.length === 0
                      ? t("applicants.emptyDepartment")
                      : t("applicants.chooseSupervisor")}
              </option>
              {filteredSupervisors.map((s) => (
                <option key={s.id} value={s.id}>
                  {" "}
                  {s.name} ({s.department.name})
                </option>
              ))}
            </Select>
          </Field>
          <Button type="submit" loading={actionLoading}>
            {t("action.save", { ns: "common" })}
          </Button>
        </form>
      )}
    </GuardedFormModal>
  );
}
