import Pagination from "../../../components/ui/Pagination";
import { useEffect, useMemo, useState } from "react";
import { ExternalLink, Images, Pencil, Plus, Trash2 } from "lucide-react";
import { useTranslation } from "react-i18next";
import { toast } from "react-toastify";
import FloatingActionButton from "../../../components/ui/FloatingActionButton";
import layout from "../../../components/layout/PageLayout.module.css";
import Button from "../../../components/ui/Button";
import { Field, Input, Textarea } from "../../../components/ui/Field";
import FileUpload from "../../../components/ui/FileUpload";
import GuardedFormModal from "../../../components/ui/GuardedFormModal";
import Loading from "../../../components/ui/Loading";
import Modal from "../../../components/ui/Modal";
import {
  deleteGalleryPhoto,
  galleryImageUrl,
  getGalleryPage,
  saveGalleryPhoto,
} from "../../../Api/galleryApi";
import styles from "./GalleryPage.module.css";

function errorMessage(error, fallback) {
  const data = error.response?.data;
  return data?.errors ? Object.values(data.errors).flat().join(" ") : fallback;
}

const TITLE_LIMIT = 80;
const DESCRIPTION_LIMIT = 250;

function PhotoEditor({ photo, onClose, onSaved }) {
  const { t, i18n } = useTranslation("gallery");
  const initialValues = useMemo(() => ({
    title: photo?.title || "",
    description: photo?.description || "",
    image: null,
  }), [photo]);
  const [title, setTitle] = useState(initialValues.title);
  const [description, setDescription] = useState(initialValues.description);
  const [image, setImage] = useState(null);
  const [preview, setPreview] = useState("");
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    if (!image) { setPreview(""); return; }
    const url = URL.createObjectURL(image);
    setPreview(url);
    return () => URL.revokeObjectURL(url);
  }, [image]);

  const trimmedTitle = title.trim();
  const trimmedDescription = description.trim();
  const titleChanged = !photo || trimmedTitle !== initialValues.title.trim();
  const descriptionChanged = !photo || trimmedDescription !== initialValues.description.trim();
  const titleCount = Array.from(trimmedTitle).length;
  const descriptionCount = Array.from(trimmedDescription).length;
  const titleTooLong = titleChanged && titleCount > TITLE_LIMIT;
  const descriptionTooLong = descriptionChanged && descriptionCount > DESCRIPTION_LIMIT;
  const canSave = Boolean(trimmedTitle && (photo || image) && !titleTooLong && !descriptionTooLong);
  const number = new Intl.NumberFormat(i18n.language);
  const counter = (count, limit) => <bdi dir="ltr">{number.format(count)} / {number.format(limit)}</bdi>;

  async function handleSubmit(event, markSubmitted) {
    event.preventDefault();
    if (busy || !canSave) return;
    setBusy(true);
    setError("");
    try {
      await saveGalleryPhoto(photo?.id, {
        title: titleChanged ? trimmedTitle : undefined,
        description: descriptionChanged ? trimmedDescription : undefined,
        image,
      });
      markSubmitted();
      onSaved();
    } catch (requestError) {
      setError(errorMessage(requestError, t("saveError")));
      setBusy(false);
    }
  }

  const previewUrl = preview || (photo && galleryImageUrl(photo));
  return (
    <GuardedFormModal
      title={t(photo ? "edit" : "add")}
      initialValues={initialValues}
      currentValues={{ title, description, image }}
      isSubmitting={busy}
      onClose={onClose}
      onDiscard={() => {
        setTitle(initialValues.title);
        setDescription(initialValues.description);
        setImage(null);
      }}
      dialogClassName={styles.modalDialog}
    >
      {({ requestClose, markSubmitted }) => (
        <form className={styles.form} onSubmit={(event) => handleSubmit(event, markSubmitted)}>
          {previewUrl && <img className={styles.preview} src={previewUrl} alt={t("preview")} />}
          <FileUpload
            label={t(photo ? "replaceImage" : "image")}
            required={!photo}
            accept=".jpg,.jpeg,.png,.webp"
            maxBytes={8 * 1024 ** 2}
            file={image}
            disabled={busy}
            onSelect={file => { setError(""); setImage(file); }}
            onRemove={() => { setError(""); setImage(null); }}
          />
          <p className={styles.muted}>{t("fileHint")}</p>
          <Field label={t("photoTitle")} help={counter(titleCount, TITLE_LIMIT)}
            error={titleTooLong ? t("common:formValidation.tooLong", { limit: TITLE_LIMIT }) : undefined}>
            <Input value={title} onChange={event => setTitle(event.target.value)}
              dir="auto" required disabled={busy} />
          </Field>
          <Field label={t("caption")} help={counter(descriptionCount, DESCRIPTION_LIMIT)}
            error={descriptionTooLong ? t("common:formValidation.tooLong", { limit: DESCRIPTION_LIMIT }) : undefined}>
            <Textarea value={description} onChange={event => setDescription(event.target.value)}
              dir="auto" disabled={busy} />
          </Field>
          {error && <p className={styles.error} role="alert">{error}</p>}
          <div className={styles.formActions}>
            <Button variant="secondary" onClick={requestClose} disabled={busy}>{t("cancel")}</Button>
            <Button type="submit" loading={busy} disabled={!canSave}>
              {t(photo ? "save" : "publish")}
            </Button>
          </div>
        </form>
      )}
    </GuardedFormModal>
  );
}

function DeletePhoto({ photo, onClose, onDeleted }) {
  const { t } = useTranslation("gallery");
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);

  async function remove() {
    if (busy) return;
    setBusy(true);
    setError("");
    try {
      await deleteGalleryPhoto(photo.id);
      onDeleted();
    } catch (requestError) {
      setError(errorMessage(requestError, t("deleteError")));
      setBusy(false);
    }
  }

  return (
    <Modal size="small" title={t("delete")} onClose={() => { if (!busy) onClose(); }}
      footer={
        <>
          <Button variant="secondary" onClick={onClose} disabled={busy}>{t("cancel")}</Button>
          <Button icon={Trash2} onClick={remove} loading={busy}>{t("delete")}</Button>
        </>
      }
    >
      <p>{t("confirmDelete", { title: photo.title })}</p>
      {error && <p className={styles.error} role="alert">{error}</p>}
    </Modal>
  );
}

const guestUrl = import.meta.env.VITE_GUEST_URL;

export default function GalleryPage() {
  const { t } = useTranslation("gallery");
  const [result, setResult] = useState(null);
  const [page, setPage] = useState(1);
  const [version, setVersion] = useState(0);
  const [dialog, setDialog] = useState(null);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    const controller = new AbortController();
    setFailed(false);
    getGalleryPage(page, controller.signal)
      .then(data => {
        if (controller.signal.aborted) return;
        if (page > data.last_page) setPage(data.last_page);
        else setResult({ ...data, version });
      })
      .catch(() => { if (!controller.signal.aborted) setFailed(true); });
    return () => controller.abort();
  }, [page, version]);

  const loading = result?.current_page !== page || result?.version !== version;
  const reload = () => setVersion(value => value + 1);
  const close = () => setDialog(null);
  const photos = result?.data ?? [];

  return (
    <div className={layout.stack}>
      <header className={styles.heading}>
        {/* <p>{t("intro")}</p> */}
        <div className={styles.headerActions}>
          {guestUrl && (
            <a href={guestUrl.replace(/\/+$/, "") + "/gallery"} target="_blank" rel="noopener noreferrer">
              {t("openPublic")} <ExternalLink size={15} aria-hidden="true" />
            </a>
          )}
        </div>
      </header>
      <FloatingActionButton icon={Plus} onClick={() => setDialog({ action: "edit" })}>{t("add")}</FloatingActionButton>
      {failed ? (
        <div className={styles.empty} role="alert">
          <p>{t("loadError")}</p>
          <Button variant="secondary" onClick={reload}>{t("retry")}</Button>
        </div>
      ) : loading ? <Loading /> : photos.length === 0 ? (
        <div className={styles.empty}>
          <Images size={32} aria-hidden="true" />
          <h2>{t("empty")}</h2>
          <p>{t("emptyHint")}</p>
        </div>
      ) : (
        <>
          <ul className={styles.grid}>
            {photos.map(photo => (
              <li className={styles.card} key={photo.id}>
                <img src={galleryImageUrl(photo)} alt={photo.title} loading="lazy" decoding="async" />
                <div className={styles.details}>
                  <h2 dir="auto">{photo.title}</h2>
                  {photo.description && <p dir="auto">{photo.description}</p>}
                </div>
                <div className={styles.cardActions}>
                  <Button variant="secondary" size="sm" icon={Pencil} aria-label={t("editNamed", { title: photo.title })}
                    onClick={() => setDialog({ action: "edit", photo })}>{t("edit")}</Button>
                  <Button variant="soft" size="sm" icon={Trash2} aria-label={t("deleteNamed", { title: photo.title })}
                    onClick={() => setDialog({ action: "delete", photo })}>{t("delete")}</Button>
                </div>
              </li>
            ))}
          </ul>
          <Pagination currentPage={page} totalPages={result.last_page} onPageChange={setPage} label={t("pagination")} />
        </>
      )}
      {dialog?.action === "edit" && (
        <PhotoEditor photo={dialog.photo} onClose={close} onSaved={() => {
          toast.success(t(dialog.photo ? "updated" : "published"));
          if (!dialog.photo) setPage(1);
          close();
          reload();
        }} />
      )}
      {dialog?.action === "delete" && (
        <DeletePhoto photo={dialog.photo} onClose={close} onDeleted={() => {
          toast.success(t("deleted"));
          close();
          reload();
        }} />
      )}
    </div>
  );
}
