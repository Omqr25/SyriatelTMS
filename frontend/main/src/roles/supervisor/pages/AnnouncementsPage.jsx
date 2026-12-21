import { AnnouncementCard, AnnouncementDetailsDialog } from "../../../components/listings/ListingCard";
import Pagination from "../../../components/ui/Pagination";
import useCardPage, { cardPageSizes } from "../../../hooks/useCardPage";
import FloatingActionButton from "../../../components/ui/FloatingActionButton";
import layout from "../../../components/layout/PageLayout.module.css";
import { Megaphone } from "lucide-react";
import { useId, useState } from "react";
import { useTranslation } from "react-i18next";
import Button from "../../../components/ui/Button";
import Card from "../../../components/ui/Card";
import { Field, Input, Textarea } from "../../../components/ui/Field";
import form from "../../../components/ui/Form.module.css";
import GuardedFormModal from "../../../components/ui/GuardedFormModal";

import useAnnouncements from "../../../hooks/useAnnouncements.js";
import Loading from "../../../components/ui/Loading.jsx";
import { getAllAnnouncementsSupervisorApi, sendAnnouncementsSupervisorApi } from "../../../Api/SupervisorApi/supervisorApi";

const INITIAL_VALUES = { title: "", details: "" };

export default function AnnouncementsPage() {
  const { t } = useTranslation("hr");
  const formId = useId();
  const { announcements, sendingContext, loading, loadingCreate, sendAnnouncement } = useAnnouncements(
    getAllAnnouncementsSupervisorApi, sendAnnouncementsSupervisorApi,
  );
  const program = sendingContext?.program;
  const blockedReason = sendingContext?.blocked_reason;
  const cards = useCardPage(announcements, cardPageSizes.announcements);
  const [openAnnouncementId, setOpenAnnouncementId] = useState(null);
  const openAnnouncement = announcements.find(({ id }) => id === openAnnouncementId);
  const [showAdd, setShowAdd] = useState(false);
  const [values, setValues] = useState(INITIAL_VALUES);

  const closeAndReset = () => {
    setValues(INITIAL_VALUES);
    setShowAdd(false);
  };

  const handleSubmit = async (e, forceClose) => {
    e.preventDefault();
    if (!program) return;
    const sent = await sendAnnouncement({
      training_program_id: program.id,
      title: values.title,
      description: values.details,
    });
    if (sent) {
      cards.pagination.onPageChange(1);
      setValues(INITIAL_VALUES);
      forceClose();
    }
  };

  return (
    <div className={layout.stack} data-page-scroll="">
      {loading ? <Loading /> : <>
        <FloatingActionButton icon={Megaphone} disabled={!program} onClick={() => { setValues(INITIAL_VALUES); setShowAdd(true); }}>
          {t("announcements.send")}
        </FloatingActionButton>

        {blockedReason && <Card>
          <p>{t(blockedReason === "multiple_in_progress" ? "announcements.multipleInProgress" : "announcements.noActiveProgram")}</p>
        </Card>}

        {cards.items.map((announcement) => (
          <AnnouncementCard key={announcement.id} title={announcement.title}
            onOpen={() => setOpenAnnouncementId(announcement.id)} />
        ))}
        <Pagination {...cards.pagination} />

        {openAnnouncement && (
          <AnnouncementDetailsDialog announcement={openAnnouncement} audience={t("announcements.assignedTrainees")}
            onClose={() => setOpenAnnouncementId(null)} />
        )}

        {showAdd && (
          <GuardedFormModal
            title={t("announcements.send")}
            footer={({ requestClose }) => (
              <>
                <Button variant="secondary" disabled={loadingCreate} onClick={requestClose}>{t("common:action.cancel")}</Button>
                <Button type="submit" form={formId} loading={loadingCreate}>
                  {t("action.save", { ns: "common" })}
                </Button>
              </>
            )}
            initialValues={INITIAL_VALUES}
            currentValues={values}
            isSubmitting={loadingCreate}
            onClose={closeAndReset}
            onDiscard={() => setValues(INITIAL_VALUES)}
          >
            {({ forceClose }) => (
              <form id={formId} className={form.form} onSubmit={(e) => handleSubmit(e, forceClose)}>
                {program && <p>{t("workspace.program")} · <bdi>{program.name}</bdi></p>}
                <Field localizeValidation label={t("announcements.title")}>
                  <Input
                    name="title"
                    required
                    maxLength={100}
                    value={values.title}
                    onChange={(e) => setValues((prev) => ({ ...prev, title: e.target.value }))}
                  />
                </Field>
                <Field localizeValidation label={t("announcements.details")}>
                  <Textarea
                    name="details"
                    required
                    maxLength={2000}
                    value={values.details}
                    onChange={(e) => setValues((prev) => ({ ...prev, details: e.target.value }))}
                  />
                </Field>
              </form>
            )}
          </GuardedFormModal>
        )}
      </>}
    </div>
  );
}
