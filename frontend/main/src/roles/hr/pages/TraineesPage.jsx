import TableActionButton from "../../../components/ui/TableActionButton";
import { UserMinus } from "lucide-react";
import { useTranslation } from "react-i18next";
import Table from "../../../components/ui/Table";

import styles from "./Pages.module.css";
import useTrainees from "../../../hooks/HrHooks/useTrainees";
import Button from "../../../components/ui/Button";
import { useId, useState } from "react";
import { toast } from "react-toastify";
import GuardedFormModal from "../../../components/ui/GuardedFormModal";
import { Field, Input, Select } from "../../../components/ui/Field";
import form from "../../../components/ui/Form.module.css";
import Pagination from "../../../components/ui/Pagination";
import SearchFilterBar from "../../../components/ui/SearchFilterBar";
import StatusBadge from "../../../components/ui/StatusBadge";

export default function TraineesPage() {
  const { t } = useTranslation("hr");
  const formId = useId();
  const c = (key, opts) => t(key, { ns: "common", ...opts });
  // const {  getDepartment } = useData();
  const { trainees, loading, fireTrainee,page,pagination ,setPage,
    filters,
    appliedFilters,
    error,
    updateFilter,
    isSearchMode,
    searchPage,
    searchPagination,
    changeSearchPage
  } = useTrainees();
  const [trainee, setTrainee] = useState("");
  const [fireTraineeModel, setFireTraineeModel] = useState(false);
  const [reason, setReason] = useState("");
  const [loadingFire, setLoadingFire] = useState("");
  const completed = appliedFilters.status === "completed";

  const handelFire = (tr) => {
    setTrainee(tr);
    setReason("");
    setFireTraineeModel(true);
  };

  const closeModal = () => {
    setTrainee("");
    setReason("");
    setFireTraineeModel(false);
  };

  const handleSubmit = async (e, forceClose) => {
     e.preventDefault();
    setLoadingFire(true);
    console.log("tr", trainee);
    try {
      await fireTrainee(trainee.id, reason);
      toast.success(t("trainees.dismissed"));
      setReason("");
      forceClose();
    } catch (error) {
      const message =
        error.response?.data?.message || error.message || t("trainees.dismissFailed");
      console.log(message);
      toast.error(Array.isArray(message) ? message.join("، ") : message);
    } finally {
      setLoadingFire(false);
    }
  };

  const columns = [
    {
      key: "id",
      align: "center",
      compact: true,
      header: t("trainees.traineeId"),
      render: (tr) => <span className={styles.id}>#{tr.id}</span>,
    },
    {
      key: "name",
      header: t("label.name", { ns: "common" }),
      render: (tr) => <strong className={styles.strong}>{tr.name}</strong>,
    },
    { key: "email", header: t("label.email", { ns: "common" }) },
    {
      key: "department",
      header: t("label.department", { ns: "common" }),
      render: (tr) => tr.department ?? "—",
    },
    {
      key: "supervisor",
      header: t("interviews.supervisor"),
      render: (tr) => tr.supervisor,
    },
    {
      key: "status",
      align: "center",
      compact: true,
      header: c("label.status"),
      render: () => <StatusBadge tone={completed ? "neutral" : "green"}>{t(`trainees.status.${appliedFilters.status}`)}</StatusBadge>,
    },
    ...(!completed ? [{
      key: "actions",
      align: "center",
      compact: true,
      header: t("label.actions", { ns: "common" }),
      render: (tr) => (
        <TableActionButton icon={UserMinus} variant="danger" label={t("trainees.dismiss")}
          onClick={() => handelFire(tr)} />
      ),
    }] : []),
  ];

  return (
    <>
      <SearchFilterBar search={{
        label: c("label.search"),
        value: filters.search,
        onChange: (value) => updateFilter("search", value),
      }} rowEnd={(
        <Select
          aria-label={c("label.status")}
          value={filters.status}
          onChange={(e) => updateFilter("status", e.target.value)}
        >
          <option value="active">{t("trainees.status.active")}</option>
          <option value="completed">{t("trainees.status.completed")}</option>
        </Select>
      )} />

      <div aria-busy={loading} style={{ opacity: loading ? 0.5 : 1 }}>
        <Table
          columns={columns}
          rows={trainees}
          emptyText={error ? t("trainees.loadError") : t(appliedFilters.search.trim() ? "trainees.noMatches" : "trainees.empty")}
        />

      </div>

      {isSearchMode ? (
        <Pagination
          currentPage={searchPage}
          totalPages={searchPagination.totalPages}
          onPageChange={changeSearchPage}
        />
      ) : (
        <Pagination
          currentPage={page}
          totalPages={pagination.totalPages}
          onPageChange={setPage}
        />
      )}


      {fireTraineeModel && (
        <GuardedFormModal
          title={t("label.fire", { ns: "common" }) + "-" + trainee.name}
          footer={({ requestClose }) => (
            <>
              <Button variant="secondary" disabled={loadingFire} onClick={requestClose}>{t("common:action.cancel")}</Button>
              <Button type="submit" form={formId} variant="danger" loading={loadingFire}>
                {t("trainees.dismiss")}
              </Button>
            </>
          )}
          isDirty={reason !== ""}
          isSubmitting={Boolean(loadingFire)}
          onClose={closeModal}
          onDiscard={() => setReason("")}
        >
          {({ forceClose }) => (
            <form id={formId} className={form.form} onSubmit={(e) => handleSubmit(e, forceClose)}>
              <Field localizeValidation label={t("label.reason", { ns: "common" })}>
                <Input
                  type="textarea"
                  row={3}
                  name="reason"
                  max={100}
                  value={reason}
                  onChange={(e) => setReason(e.target.value)}
                />
              </Field>

            </form>
          )}
        </GuardedFormModal>
      )}
    </>
  );
}
