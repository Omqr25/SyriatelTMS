import { Plus, Users } from "lucide-react";
import { useId, useEffect, useMemo, useState } from "react";
import { useTranslation } from "react-i18next";
import Button from "../../../components/ui/Button";
import { Field, Input, Select } from "../../../components/ui/Field";
import form from "../../../components/ui/Form.module.css";
import GuardedFormModal from "../../../components/ui/GuardedFormModal";
import FloatingActionButton from "../../../components/ui/FloatingActionButton";
import HrPageActions from "../components/HrPageActions";
import Modal from "../../../components/ui/Modal";
import Table from "../../../components/ui/Table";
import Pagination from "../../../components/ui/Pagination";
import useHrReport from "../../../hooks/HrHooks/useHrReport";
import PaginatedTable from "../../../components/ui/PaginatedTable";

import styles from "./Pages.module.css";
import useSupervisors from "../../../hooks/HrHooks/useSupervisors";
import Loading from "../../../components/ui/Loading";
import useDepartments from "../../../hooks/HrHooks/useDepartments";
import { toast } from "react-toastify";

function AddSupervisorModal({ departments, loadingCreate, createSupervisors, onClose }) {
  const { t } = useTranslation("hr");
  const formId = useId();
  const initialDepartmentId = departments.length > 0 ? String(departments[0].id) : "";
  const [values, setValues] = useState({
    name: "",
    email: "",
    phone_number: "",
    department_id: "",
  });

  useEffect(() => {
    if (departments.length > 0 && values.department_id === "") {
      setValues((prev) => ({ ...prev, department_id: String(departments[0].id) }));
    }
  }, [departments, values.department_id]);

  const effectiveDepartmentId = values.department_id !== "" ? values.department_id : initialDepartmentId;

  const initialValues = useMemo(() => ({
    name: "",
    email: "",
    phone_number: "",
    department_id: initialDepartmentId,
  }), [initialDepartmentId]);

  const currentValues = useMemo(() => ({
    ...values,
    department_id: effectiveDepartmentId,
  }), [values, effectiveDepartmentId]);

  const updateField = (key, value) => {
    setValues((prev) => ({ ...prev, [key]: value }));
  };

  const handleSubmit = async (e, forceClose) => {
    e.preventDefault();
    const formData = new FormData(e.currentTarget);
    try {
      await createSupervisors(formData);
      toast.success(t("supervisors.created"));
      forceClose();
    } catch (error) {
      const message =
        error.response?.data?.message ||
        error.message ||
        " Create department error";
      toast.error(Array.isArray(message) ? message.join("، ") : message);
    }
  };

  return (
    <GuardedFormModal
      title={t("supervisors.add")}
      footer={({ requestClose }) => (
        <>
          <Button variant="secondary" disabled={loadingCreate} onClick={requestClose}>{t("common:action.cancel")}</Button>
          <Button type="submit" form={formId} loading={loadingCreate}>
            {t("action.save", { ns: "common" })}
          </Button>
        </>
      )}
      initialValues={initialValues}
      currentValues={currentValues}
      isSubmitting={loadingCreate}
      onClose={onClose}
      onDiscard={() => setValues({
        name: "",
        email: "",
        phone_number: "",
        department_id: initialDepartmentId,
      })}
    >
      {({ forceClose }) => (
        <form id={formId} className={form.form} onSubmit={(e) => handleSubmit(e, forceClose)}>
          <Field localizeValidation label={t("supervisors.name")}>
            <Input
              name="name"
              required
              value={values.name}
              onChange={(e) => updateField("name", e.target.value)}
            />
          </Field>
          <Field localizeValidation label={t("label.email", { ns: "common" })}>
            <Input
              type="email"
              name="email"
              required
              value={values.email}
              onChange={(e) => updateField("email", e.target.value)}
            />
          </Field>
          <Field localizeValidation label={t("label.phoneNumber", { ns: "common" })}>
            <Input
              type="phone"
              name="phone_number"
              required
              value={values.phone_number}
              onChange={(e) => updateField("phone_number", e.target.value)}
            />
          </Field>
          <Field localizeValidation label={t("label.department", { ns: "common" })}>
            <Select
              name="department_id"
              required
              value={effectiveDepartmentId}
              onChange={(e) => updateField("department_id", e.target.value)}
            >
              {departments.map((d) => (
                <option key={d.id} value={d.id}>
                  {d.name}-{d.location}
                </option>
              ))}
            </Select>
          </Field>
        </form>
      )}
    </GuardedFormModal>
  );
}

function SupervisorTrainees({ supervisor, onClose }) {
  const { t } = useTranslation("hr");
  const [page, setPage] = useState(1);
  const { data, error, retry } = useHrReport(`trainer/${supervisor.id}/trainees`, { page }, true);
  const title = t("supervisors.assigned", { name: supervisor.name });

  useEffect(() => {
    if (data && page > data.last_page) setPage(data.last_page);
  }, [data, page]);

  const columns = [
    { key: "id", header: t("trainees.traineeId") },
    { key: "name", header: t("common:label.name"), render: row => <strong>{row.name ?? "—"}</strong> },
    { key: "program", header: t("nav.trainingPrograms"), render: row => row.program ?? "—" },
    { key: "status", header: t("common:label.status"), render: row => t(`historicalRecords.status.${row.status}`) },
  ];

  return (
    <Modal title={title} size="large" onClose={onClose}>
      {error || (data && !Array.isArray(data.trainees)) ? (
        <div role="alert">
          <p>{t("trainees.loadError")}</p>
          <Button variant="secondary" onClick={retry}>{t("registration.retry")}</Button>
        </div>
      ) : !data || page > data.last_page ? (
        <p role="status">{t("supervisors.loadingTrainees")}</p>
      ) : (
        <>
          <Table columns={columns} rows={data.trainees} emptyText={t("supervisors.noTrainees")} scrollLabel={title} />
          <Pagination currentPage={data.current_page} totalPages={data.last_page} onPageChange={setPage} />
        </>
      )}
    </Modal>
  );
}

export default function SupervisorsPage() {

  const { t } = useTranslation("hr");

  const [selectedSupervisor, setSelectedSupervisor] = useState(null);
  const [showAdd, setShowAdd] = useState(false);

  const { loading, supervisors, loadingCreate, createSupervisors ,refreshing} =
    useSupervisors();

  const { Departments } = useDepartments();

  const columns = [
    {
      key: "name",
      header: t("label.name", { ns: "common" }),
      render: (s) => <strong className={styles.strong}>{s.name}</strong>,
    },
    { key: "email", header: t("label.email", { ns: "common" }) },
    {
      key: "department",
      header: t("label.department", { ns: "common" }),
      render: (s) => <span className={styles.accent}>{s.department.name}</span>,
    },
    {
      key: "trainees",
      header: t("nav.trainees"),
      compact: true,
      render: supervisor => (
        <Button size="sm" variant="secondary" icon={Users} aria-haspopup="dialog"
          aria-label={t("supervisors.assigned", { name: supervisor.name })}
          onClick={() => setSelectedSupervisor(supervisor)}>
          {t("supervisors.viewTrainees")}
        </Button>
      ),
    },
  ];

  return loading ? (
    <Loading />
  ) : (
    <>
      <FloatingActionButton icon={Plus} onClick={() => setShowAdd(true)}>
        {t("supervisors.add")}
      </FloatingActionButton>
      <HrPageActions update={refreshing} />
      <PaginatedTable columns={columns} rows={supervisors} />

      {selectedSupervisor && (
        <SupervisorTrainees supervisor={selectedSupervisor} onClose={() => setSelectedSupervisor(null)} />
      )}
      {showAdd && (
        <AddSupervisorModal
          departments={Departments}
          loadingCreate={loadingCreate}
          createSupervisors={createSupervisors}
          onClose={() => setShowAdd(false)}
        />
      )}
    </>
  );
}
