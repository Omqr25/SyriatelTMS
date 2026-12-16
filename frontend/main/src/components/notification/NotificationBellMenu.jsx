import { useCallback, useEffect, useId, useMemo, useRef, useState } from "react";
import { AlertCircle, Bell, BellRing, Check, ChevronRight, RefreshCw, X } from "lucide-react";
import { useTranslation } from "react-i18next";
import { Link, useLocation } from "react-router-dom";
import {
  getInbox,
  markAllNotificationsRead,
  markNotificationRead,
} from "../../Api/notificationApi";
import { useAuth } from "../../context/AuthContext";
import { useNotifications } from "../../context/NotificationContext";
import Badge from "../ui/Badge";
import Button from "../ui/Button";
import TabBar from "../ui/TabBar";
import {
  destination,
  formatNotificationTime,
  getNotificationMeta,
} from "./notificationMeta";
import styles from "./NotificationBellMenu.module.css";

const POPOVER_LIMIT = 5;

export default function NotificationBellMenu({
  basePath,
  role,
  open: controlledOpen,
  onOpenChange,
}) {
  const { t, i18n } = useTranslation();
  const { pathname, search, hash, state } = useLocation();
  const inboxPath = `${basePath}/notification`;
  const { user } = useAuth() ?? {};
  const {
    unreadCount = null,
    countUnavailable = false,
    revision = 0,
    foregroundPush,
    dismissPush,
    refresh,
  } = useNotifications() ?? {};

  const resolvedRole = role || user?.roles?.[0];
  const [internalOpen, setInternalOpen] = useState(false);
  const open = controlledOpen !== undefined ? controlledOpen : internalOpen;
  const openRef = useRef(open);
  openRef.current = open;

  const updateOpen = useCallback((next) => {
    const resolved = typeof next === "function" ? next(openRef.current) : next;
    if (controlledOpen === undefined) setInternalOpen(resolved);
    onOpenChange?.(resolved);
  }, [controlledOpen, onOpenChange]);

  const [tab, setTab] = useState("unread");
  const [items, setItems] = useState([]);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");
  const [actionError, setActionError] = useState(false);
  const [busy, setBusy] = useState(false);
  const [reloadNonce, setReloadNonce] = useState(0);

  const containerRef = useRef(null);
  const bellButtonRef = useRef(null);
  const dialogRef = useRef(null);
  const loadedTabRef = useRef(null);
  const preferUnreadRef = useRef(true);
  const requestSeqRef = useRef(0);
  const lastPathnameRef = useRef(pathname);

  const titleId = useId();
  const dialogId = useId();
  const panelId = useId();

  const closeMenu = useCallback(({ restoreFocus = false } = {}) => {
    updateOpen(false);
    if (restoreFocus) {
      bellButtonRef.current?.focus();
    }
  }, [updateOpen]);

  useEffect(() => {
    if (lastPathnameRef.current !== pathname) {
      lastPathnameRef.current = pathname;
      updateOpen(false);
    }
  }, [pathname, updateOpen]);

  useEffect(() => {
    if (!open) {
      setActionError(false);
      return undefined;
    }

    dialogRef.current?.focus({ preventScroll: true });

    function onKeyDown(event) {
      if (event.key !== "Escape" || event.defaultPrevented) return;
      if (document.querySelector('[aria-modal="true"]')) return;
      event.preventDefault();
      closeMenu({ restoreFocus: true });
    }

    function onPointerDown(event) {
      if (containerRef.current && !containerRef.current.contains(event.target)) {
        closeMenu({ restoreFocus: false });
      }
    }

    document.addEventListener("keydown", onKeyDown);
    document.addEventListener("mousedown", onPointerDown);
    document.addEventListener("touchstart", onPointerDown);
    return () => {
      document.removeEventListener("keydown", onKeyDown);
      document.removeEventListener("mousedown", onPointerDown);
      document.removeEventListener("touchstart", onPointerDown);
    };
  }, [open, closeMenu]);

  useEffect(() => {
    if (!open) return undefined;

    const controller = new AbortController();
    const reqId = ++requestSeqRef.current;
    const isTabSwitchOrInitial = loadedTabRef.current !== tab;

    if (isTabSwitchOrInitial) {
      setLoading(true);
    }
    setError("");

    const options = {
      limit: POPOVER_LIMIT,
      filter: tab === "unread" ? "unread" : undefined,
    };

    let switchingToAll = false;
    getInbox(1, controller.signal, options)
      .then((result) => {
        if (controller.signal.aborted || reqId !== requestSeqRef.current) return;
        const list = Array.isArray(result?.data) ? result.data : [];
        const deduped = [...new Map(list.map((item) => [item.id, item])).values()];
        if (preferUnreadRef.current && tab === "unread" && !deduped.some((item) => !item.read)) {
          preferUnreadRef.current = false;
          switchingToAll = true;
          setTab("all");
          return;
        }
        preferUnreadRef.current = false;
        setItems(deduped);
        loadedTabRef.current = tab;
        setError("");
      })
      .catch((err) => {
        if (controller.signal.aborted || reqId !== requestSeqRef.current) return;
        setError(
          typeof err?.response?.data?.message === "string"
            ? err.response.data.message
            : t("hr:notificationsPage.loadError"),
        );
      })
      .finally(() => {
        if (controller.signal.aborted || reqId !== requestSeqRef.current) return;
        if (!switchingToAll) setLoading(false);
      });

    return () => controller.abort();
  }, [open, tab, revision, reloadNonce, t]);

  const visibleItems = useMemo(() => {
    const filtered = tab === "unread" ? items.filter((item) => !item.read) : items;
    return filtered.slice(0, POPOVER_LIMIT);
  }, [items, tab]);

  const hasUnread = unreadCount > 0 || items.some((item) => !item.read);

  async function handleMarkOneRead(id) {
    setBusy(true);
    setActionError(false);
    try {
      await markNotificationRead(id);
      setItems((prev) => prev.map((item) => (item.id === id ? { ...item, read: true } : item)));
      refresh?.();
    } catch {
      setActionError(true);
    } finally {
      setBusy(false);
    }
  }

  async function handleMarkAllRead() {
    setBusy(true);
    setActionError(false);
    try {
      await markAllNotificationsRead();
      setItems((prev) => prev.map((item) => ({ ...item, read: true })));
      refresh?.();
    } catch {
      setActionError(true);
    } finally {
      setBusy(false);
    }
  }

  function handleNavigateItem(item) {
    closeMenu({ restoreFocus: false });
    if (!item.read) {
      setItems((prev) => prev.map((entry) => (entry.id === item.id ? { ...entry, read: true } : entry)));
      Promise.resolve(markNotificationRead(item.id))
        .then(() => refresh?.())
        .catch(() => {});
    }
  }

  const bellAriaLabel = countUnavailable
    ? t("hr:notificationsPage.bellUnavailable")
    : unreadCount === null
      ? t("hr:notificationsPage.title")
      : t("hr:notificationsPage.bellLabel", { count: unreadCount });

  const tabs = [
    { id: "all", text: t("hr:notificationsPage.tabs.all") },
    { id: "unread", text: t("hr:notificationsPage.tabs.unread"), count: unreadCount ?? undefined },
  ];

  useEffect(() => {
    if (open && foregroundPush) dismissPush();
  }, [open, foregroundPush, dismissPush]);

  const pushPath = foregroundPush?.inbox_path;
  const pushTarget = pushPath === `${inboxPath}/${foregroundPush?.notification_id}`
    || (basePath === "/trainee" && /^\/trainee\/surveys\/[1-9]\d*$/.test(pushPath))
    ? pushPath : inboxPath;

  const justNowLabel = t("hr:notificationsPage.justNow");

  return (
    <div ref={containerRef} className={styles.wrapper}>
      <button
        ref={bellButtonRef}
        type="button"
        className="headerControl"
        aria-label={bellAriaLabel}
        aria-expanded={open}
        aria-haspopup="dialog"
        aria-controls={open ? dialogId : undefined}
        onClick={() => {
          if (!open) {
            preferUnreadRef.current = true;
            loadedTabRef.current = null;
            setTab("unread");
            setItems([]);
            setError("");
            setLoading(true);
          }
          updateOpen(!open);
        }}
      >
        <BellRing className="headerBell" size={19} aria-hidden="true" />
        {(unreadCount > 0 || countUnavailable) && (
          <span className={styles.unreadBadge} aria-hidden="true">
            {unreadCount > 99 ? "99+" : unreadCount || "!"}
          </span>
        )}
      </button>

      <div role="status" className={styles.pushAnchor}>
        {foregroundPush && !open && (
          <div key={foregroundPush.notification_id} className={styles.push}
            onAnimationEnd={(event) => {
              if (event.target === event.currentTarget) dismissPush();
            }}
          >
            <div className={styles.pushCard}>
              <Link to={pushTarget} onClick={dismissPush}>
                {t("hr:notificationsPage.newNotification")}
                <ChevronRight size={16} aria-hidden="true" />
              </Link>
              <button type="button" aria-label={t("common:action.close")} onClick={dismissPush}>
                <X size={16} aria-hidden="true" />
              </button>
            </div>
          </div>
        )}
      </div>

      {open && (
        <>
          <div
            className={styles.backdrop}
            aria-hidden="true"
            onClick={() => closeMenu({ restoreFocus: false })}
          />
          <section
            id={dialogId}
            ref={dialogRef}
            role="dialog"
            aria-labelledby={titleId}
            tabIndex={-1}
            className={styles.popover}
          >
            <div className={styles.dragHandle} aria-hidden="true" />

            <header className={styles.header}>
              <div className={styles.headerTitleGroup}>
                <h2 id={titleId} className={styles.title}>
                  {t("hr:notificationsPage.title")}
                </h2>
                {unreadCount > 0 && (
                  <Badge tone="red">
                    {unreadCount > 99 ? "99+" : unreadCount}
                  </Badge>
                )}
              </div>

              <div className={styles.headerActions}>
                <Button
                  size="sm"
                  variant="secondary"
                  disabled={busy || !hasUnread}
                  onClick={handleMarkAllRead}
                >
                  {t("hr:notificationsPage.markAllRead")}
                </Button>
                <button
                  type="button"
                  className={styles.closeBtn}
                  onClick={() => closeMenu({ restoreFocus: true })}
                  aria-label={t("hr:notificationsPage.closePopover")}
                >
                  <X size={18} aria-hidden="true" />
                </button>
              </div>
            </header>

            <div className={styles.tabsBar}>
              <TabBar
                embedded
                label={t("hr:notificationsPage.quickInbox")}
                tabs={tabs}
                prefix="bell-popover"
                panelId={panelId}
                selected={tab}
                select={(nextTab) => {
                  preferUnreadRef.current = false;
                  setTab(nextTab);
                  return true;
                }}
              />
            </div>

            <div
              id={panelId}
              role="tabpanel"
              aria-labelledby={`bell-popover-tab-${tab}`}
              className={styles.body}
            >
              {actionError && (
                <div className={styles.inlineAlert} role="alert">
                  <AlertCircle size={15} aria-hidden="true" />
                  <span>{t("hr:notificationsPage.markError")}</span>
                </div>
              )}

              {error && visibleItems.length > 0 && (
                <div className={styles.inlineError} role="alert">
                  <span>{error}</span>
                  <button
                    type="button"
                    className={styles.retryInlineBtn}
                    onClick={() => setReloadNonce((n) => n + 1)}
                  >
                    <RefreshCw size={13} aria-hidden="true" />
                    <span>{t("hr:notificationsPage.retry")}</span>
                  </button>
                </div>
              )}

              {loading && visibleItems.length === 0 ? (
                <div className={styles.stateBox}>
                  <span className={styles.spinner} aria-hidden="true" />
                  <p className={styles.stateDesc}>{t("hr:notificationsPage.loading")}</p>
                </div>
              ) : error && visibleItems.length === 0 ? (
                <div className={styles.stateBox} role="alert">
                  <div className={styles.stateIconError}>
                    <AlertCircle size={20} aria-hidden="true" />
                  </div>
                  <p className={styles.stateDesc}>{error}</p>
                  <Button
                    size="sm"
                    variant="secondary"
                    icon={RefreshCw}
                    onClick={() => setReloadNonce((n) => n + 1)}
                  >
                    {t("hr:notificationsPage.retry")}
                  </Button>
                </div>
              ) : visibleItems.length > 0 ? (
                <div className={styles.list}>
                  {visibleItems.map((item) => {
                    const { tone, Icon } = getNotificationMeta(item.type);
                    const href = destination(item, resolvedRole);
                    const { relative, exact } = formatNotificationTime(
                      item.created_at,
                      i18n.language,
                      justNowLabel,
                    );
                    const isUnread = !item.read;

                    return (
                      <article
                        key={item.id}
                        className={`${styles.item} ${isUnread ? styles.itemUnread : ""}`}
                      >
                        <div className={`${styles.iconTile} ${styles[`tone_${tone}`]}`}>
                          <Icon size={18} aria-hidden="true" />
                        </div>

                        <div className={styles.itemBody}>
                          <div className={styles.itemTop}>
                            <h3 className={`${styles.itemTitle} ${isUnread ? styles.itemTitleUnread : ""}`}>
                              {item.title}
                            </h3>
                            {isUnread && (
                              <span
                                className={styles.unreadDot}
                                aria-label={t("hr:notificationsPage.unread")}
                              />
                            )}
                          </div>

                          {item.description && (
                            <p className={styles.itemDesc}>{item.description}</p>
                          )}

                          {(relative || item.notifier_name) && (
                            <div className={styles.itemMeta}>
                              {item.notifier_name && (
                                <span className={styles.sender}>{item.notifier_name}</span>
                              )}
                              {relative && (
                                <time
                                  className={styles.itemTime}
                                  dateTime={typeof item.created_at === "string" ? item.created_at : undefined}
                                  title={exact || undefined}
                                >
                                  {relative}
                                </time>
                              )}
                            </div>
                          )}

                          {(isUnread || href) && (
                            <div className={styles.itemActions}>
                              {isUnread && (
                                <button
                                  type="button"
                                  className={styles.markReadBtn}
                                  disabled={busy}
                                  onClick={() => handleMarkOneRead(item.id)}
                                >
                                  <Check size={13} aria-hidden="true" />
                                  <span>{t("hr:notificationsPage.markRead")}</span>
                                </button>
                              )}
                              {href && (
                                <Link
                                  to={href}
                                  className={styles.detailsLink}
                                  onClick={() => handleNavigateItem(item)}
                                >
                                  <span>{t("common:action.viewDetails")}</span>
                                  <ChevronRight size={14} className={styles.chevron} aria-hidden="true" />
                                </Link>
                              )}
                            </div>
                          )}
                        </div>
                      </article>
                    );
                  })}
                </div>
              ) : (
                <div className={styles.stateBox}>
                  <div className={styles.stateIcon}>
                    <Bell size={20} aria-hidden="true" />
                  </div>
                  <h3 className={styles.stateTitle}>
                    {tab === "unread"
                      ? t("hr:notificationsPage.emptyUnreadTitle")
                      : t("hr:notificationsPage.emptyTitle")}
                  </h3>
                  <p className={styles.stateDesc}>
                    {tab === "unread"
                      ? t("hr:notificationsPage.emptyUnreadDescription")
                      : t("hr:notificationsPage.emptyDescription")}
                  </p>
                </div>
              )}
            </div>

            <footer className={styles.footer}>
              <Link
                to={inboxPath}
                state={pathname.replace(/\/$/, "") === inboxPath ? state : { notificationsReturn: pathname + search + hash }}
                className={styles.viewAllLink}
                onClick={() => closeMenu({ restoreFocus: false })}
              >
                <span>{t("hr:notificationsPage.viewAll")}</span>
                <ChevronRight size={15} className={styles.chevron} aria-hidden="true" />
              </Link>
            </footer>
          </section>
        </>
      )}
    </div>
  );
}
