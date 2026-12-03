import { useEffect, useMemo, useState } from "react";
import { Bell, BellRing, CheckCheck, ChevronRight, RefreshCw } from "lucide-react";
import { useTranslation } from "react-i18next";
import { Link } from "react-router-dom";

import { getInbox, markAllNotificationsRead, markNotificationRead } from "../../Api/notificationApi";
import { useNotifications } from "../../context/NotificationContext";
import { useAuth } from "../../context/AuthContext";
import Badge from "../ui/Badge";
import Button from "../ui/Button";
import Card from "../ui/Card";
import Pagination from "../ui/Pagination";
import SearchFilterBar from "../ui/SearchFilterBar";
import TabBar from "../ui/TabBar";
import {
  destination,
  formatNotificationTime,
  getDateGroup,
  getNotificationMeta,
  isActionableType,
} from "./notificationMeta";
import styles from "./NotificationsPage.module.css";

const GROUP_ORDER = ["today", "yesterday", "earlier"];
const SEARCH_DEBOUNCE_MS = 300;

function matchesTab(item, tab) {
  if (tab === "unread") return !item.read;
  if (tab === "action") return isActionableType(item.type);
  if (tab === "announcements") return item.type === "announcement";
  return true;
}

function matchesSearch(item, searchQuery) {
  if (!searchQuery) return true;
  const query = searchQuery.toLowerCase();
  const title = (item.title ?? "").toLowerCase();
  const description = (item.description ?? "").toLowerCase();
  const notifier = (item.notifier_name ?? "").toLowerCase();
  return title.includes(query) || description.includes(query) || notifier.includes(query);
}

function getPushBarMeta(pushStatus) {
  if (["enabled", "disabling", "disable-failed"].includes(pushStatus)) {
    return {
      mode: "disable",
      badgeTone: "green",
      badgeKey: "notificationsPage.pushEnabledBadge",
      hintKey: "notificationsPage.pushEnabledHint",
      alert: pushStatus === "disable-failed"
        ? { key: "notificationsPage.disableBrowserPushError", isError: true }
        : null,
    };
  }
  if (["available", "registering", "failed"].includes(pushStatus)) {
    return {
      mode: "enable",
      badgeTone: "neutral",
      badgeKey: "notificationsPage.pushOffBadge",
      hintKey: "notificationsPage.pushOffHint",
      alert: pushStatus === "failed"
        ? { key: "notificationsPage.browserPushError", isError: true }
        : null,
    };
  }
  if (pushStatus === "blocked") {
    return {
      mode: "none",
      badgeTone: "amber",
      badgeKey: "notificationsPage.pushBlockedBadge",
      hintKey: null,
      alert: { key: "notificationsPage.browserPushBlocked", isError: true },
    };
  }
  return {
    mode: "none",
    badgeTone: "neutral",
    badgeKey: "notificationsPage.pushUnavailableBadge",
    hintKey: null,
    alert: pushStatus === "unavailable"
      ? { key: "notificationsPage.browserPushUnavailable", isError: false }
      : null,
  };
}

export default function NotificationsPage() {
  const { t, i18n } = useTranslation(["hr", "common"]);
  const {
    unreadCount,
    revision,
    refresh,
    pushStatus,
    enableBrowserPush,
    disableBrowserPush,
  } = useNotifications() ?? {};
  const { user } = useAuth();

  const [notifications, setNotifications] = useState([]);
  const [marking, setMarking] = useState(false);
  const [actionError, setActionError] = useState(false);
  const [tab, setTab] = useState("all");
  const [searchInput, setSearchInput] = useState("");
  const [searchQuery, setSearchQuery] = useState("");
  const [page, setPage] = useState(1);
  const [meta, setMeta] = useState({
    current_page: 1,
    last_page: 1,
    total: 0,
    per_page: 10,
  });
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const isArabic = (i18n.language || "").startsWith("ar");
  const role = user?.roles?.[0];

  useEffect(() => {
    const trimmed = searchInput.trim();
    if (trimmed === searchQuery) return undefined;

    const timer = setTimeout(() => {
      setPage(1);
      setLoading(true);
      setSearchQuery(trimmed);
    }, SEARCH_DEBOUNCE_MS);

    return () => clearTimeout(timer);
  }, [searchInput, searchQuery]);

  useEffect(() => {
    const request = new AbortController();
    const options = {};
    if (tab !== "all") options.filter = tab;
    if (searchQuery) options.search = searchQuery;

    const inboxRequest = Object.keys(options).length > 0
      ? getInbox(page, request.signal, options)
      : getInbox(page, request.signal);

    inboxRequest
      .then((result) => {
        if (request.signal.aborted) return;
        const nextMeta = result.meta ?? {};
        if (nextMeta.last_page >= 1 && page > nextMeta.last_page) {
          setLoading(true);
          setPage(nextMeta.last_page);
          return;
        }
        setNotifications([...new Map(result.data.map((item) => [item.id, item])).values()]);
        setMeta((prev) => ({
          ...prev,
          ...nextMeta,
        }));
        setError("");
      })
      .catch((err) => {
        if (!request.signal.aborted) {
          setError(
            typeof err.response?.data?.message === "string"
              ? err.response.data.message
              : t("notificationsPage.loadError"),
          );
        }
      })
      .finally(() => {
        if (!request.signal.aborted) {
          setLoading(false);
        }
      });

    return () => request.abort();
  }, [page, revision, searchQuery, t, tab]);

  const markRead = async (id) => {
    setMarking(true);
    setActionError(false);
    try {
      await (id === undefined ? markAllNotificationsRead() : markNotificationRead(id));
      refresh?.();
    } catch {
      setActionError(true);
    } finally {
      setMarking(false);
    }
  };

  const handleTabChange = (nextTab) => {
    if (nextTab === tab) return false;
    setTab(nextTab);
    setPage(1);
    setLoading(true);
    return true;
  };

  const handleSearchChange = (value) => {
    setSearchInput(value);
  };

  const handleClearSearch = () => {
    setSearchInput("");
    if (searchQuery !== "") {
      setPage(1);
      setLoading(true);
      setSearchQuery("");
    }
  };

  const resetFilters = () => {
    setTab("all");
    setSearchInput("");
    setSearchQuery("");
    setPage(1);
    setLoading(true);
  };

  const handleRetry = () => {
    if (notifications.length === 0) {
      setLoading(true);
    }
    setError("");
    refresh?.();
  };

  const changePage = (newPage) => {
    if (newPage < 1 || newPage > meta.last_page || newPage === meta.current_page) {
      return;
    }
    setLoading(true);
    if (newPage === page) refresh?.();
    else setPage(newPage);
  };

  const visibleNotifications = useMemo(
    () => notifications.filter((item) => matchesTab(item, tab) && matchesSearch(item, searchQuery)),
    [notifications, searchQuery, tab],
  );

  const groupedNotifications = useMemo(() => {
    const buckets = { today: [], yesterday: [], earlier: [] };
    for (const item of visibleNotifications) {
      const groupKey = getDateGroup(item.created_at);
      (buckets[groupKey] ?? buckets.earlier).push(item);
    }
    return GROUP_ORDER
      .filter((key) => buckets[key].length > 0)
      .map((key) => ({ key, items: buckets[key] }));
  }, [visibleNotifications]);

  const pushMeta = getPushBarMeta(pushStatus);
  const isFiltered = searchQuery !== "" || (tab !== "all" && tab !== "unread");
  const emptyTitleKey = isFiltered
    ? "notificationsPage.emptyFilteredTitle"
    : tab === "unread"
      ? "notificationsPage.emptyUnreadTitle"
      : "notificationsPage.emptyTitle";
  const emptyDescriptionKey = isFiltered
    ? "notificationsPage.emptyFilteredDescription"
    : tab === "unread"
      ? "notificationsPage.emptyUnreadDescription"
      : "notificationsPage.emptyDescription";

  return (
    <div
      className={styles.page}
      dir={isArabic ? "rtl" : "ltr"}
      lang={isArabic ? "ar" : "en"}
    >
      <header className={styles.header}>
        <div className={styles.headerMain}>
          <span className={styles.headerIcon} aria-hidden="true">
            <Bell size={23} />
          </span>

          <div className={styles.headerContent}>
            <div className={styles.titleRow}>
              <h1>{t("notificationsPage.title")}</h1>
              <div className={styles.headerBadges}>
                {unreadCount != null && (
                  <Badge tone={unreadCount > 0 ? "red" : "neutral"}>
                    {`${t("notificationsPage.unread")}: ${unreadCount}`}
                  </Badge>
                )}
                <Badge tone="neutral">
                  {t("notificationsPage.totalCount", { count: meta.total })}
                </Badge>
              </div>
            </div>
            <p className={styles.subtitle}>{t("notificationsPage.subtitle")}</p>
          </div>
        </div>

        <div className={styles.headerActions}>
          <Button
            variant="secondary"
            icon={CheckCheck}
            disabled={marking || unreadCount === 0}
            onClick={() => markRead()}
          >
            {t("notificationsPage.markAllRead")}
          </Button>
        </div>
      </header>

      <Card className={styles.pushBar} padded={false}>
        <div className={styles.pushMain}>
          <span className={styles.pushIcon} aria-hidden="true">
            <BellRing size={19} />
          </span>

          <div className={styles.pushContent}>
            <div className={styles.pushTitleRow}>
              <strong>{t("notificationsPage.pushTitle")}</strong>
              <Badge tone={pushMeta.badgeTone}>{t(pushMeta.badgeKey)}</Badge>
            </div>
            {pushMeta.hintKey && (
              <p className={styles.pushHint}>{t(pushMeta.hintKey)}</p>
            )}
          </div>

          {pushMeta.mode !== "none" && (
            <div className={styles.pushActions}>
              {pushMeta.mode === "enable" ? (
                <Button
                  size="sm"
                  variant="secondary"
                  loading={pushStatus === "registering"}
                  onClick={() => enableBrowserPush()}
                >
                  {t("notificationsPage.enableBrowserPush")}
                </Button>
              ) : (
                <Button
                  size="sm"
                  variant="secondary"
                  loading={pushStatus === "disabling"}
                  onClick={disableBrowserPush}
                >
                  {t("notificationsPage.disableBrowserPush")}
                </Button>
              )}
            </div>
          )}
        </div>

        {pushMeta.alert && (
          <p
            className={`${styles.pushFeedback} ${pushMeta.alert.isError ? styles.pushFeedbackError : ""}`}
            role="alert"
          >
            {t(pushMeta.alert.key)}
          </p>
        )}
      </Card>

      {error && (
        <div className={styles.errorMessage} role="alert">
          <p>{error}</p>
          <Button size="sm" variant="secondary" icon={RefreshCw} onClick={handleRetry}>
            {t("notificationsPage.retry")}
          </Button>
        </div>
      )}

      {actionError && (
        <p className={styles.actionAlert} role="alert">
          {t("notificationsPage.markError")}
        </p>
      )}

      <div className={styles.controls}>
        <div className={styles.tabsWrap}>
          <TabBar
            embedded
            label={t("notificationsPage.title")}
            prefix="notifications"
            panelId="notifications-panel"
            selected={tab}
            select={handleTabChange}
            tabs={[
              { id: "all", text: t("notificationsPage.tabs.all") },
              {
                id: "unread",
                text: t("notificationsPage.tabs.unread"),
                count: unreadCount > 0 ? unreadCount : undefined,
              },
              { id: "action", text: t("notificationsPage.tabs.action") },
              { id: "announcements", text: t("notificationsPage.tabs.announcements") },
            ]}
          />
        </div>

        <SearchFilterBar
          search={{
            label: t("notificationsPage.searchPlaceholder"),
            placeholder: t("notificationsPage.searchPlaceholder"),
            value: searchInput,
            maxLength: 120,
            onChange: handleSearchChange,
            onClear: handleClearSearch,
          }}
        />
      </div>

      {(loading || visibleNotifications.length > 0 || !error) && (
        <Card
          className={styles.feedCard}
          padded={false}
          id="notifications-panel"
          role="tabpanel"
          aria-labelledby={`notifications-tab-${tab}`}
        >
          {loading ? (
            <div className={styles.statusMessage} role="status" aria-live="polite">
              <span className={styles.spinner} aria-hidden="true" />
              <p>{t("notificationsPage.loading")}</p>
            </div>
          ) : groupedNotifications.length > 0 ? (
            <div className={styles.feedGroups}>
              {groupedNotifications.map(({ key, items }) => (
                <section
                  key={key}
                  className={styles.dateGroup}
                  aria-labelledby={`notifications-group-${key}`}
                >
                  <header className={styles.groupHeader}>
                    <h2 id={`notifications-group-${key}`}>
                      {t(`notificationsPage.groups.${key}`)}
                    </h2>
                    <span className={styles.groupCount}>{items.length}</span>
                  </header>

                  <div className={styles.notificationList}>
                    {items.map((notification) => {
                      const href = destination(notification, role);
                      const { tone, Icon } = getNotificationMeta(notification.type);
                      const { relative, exact } = formatNotificationTime(
                        notification.created_at,
                        i18n.language,
                        t("notificationsPage.justNow"),
                      );
                      const isUnread = !notification.read;

                      return (
                        <article
                          key={notification.id}
                          className={`${styles.notificationItem} ${isUnread ? styles.notificationUnread : ""}`}
                        >
                          <div
                            className={`${styles.notificationIcon} ${styles[`tone_${tone}`]}`}
                            aria-hidden="true"
                          >
                            <Icon size={20} />
                          </div>

                          <div className={styles.notificationContent}>
                            <div className={styles.itemHeader}>
                              <h3 className={isUnread ? styles.titleUnread : styles.titleRead}>
                                <span>{notification.title}</span>
                                {isUnread && (
                                  <span
                                    className={styles.unread}
                                    aria-label={t("notificationsPage.unread")}
                                  />
                                )}
                              </h3>
                              {(relative || exact) && (
                                <time
                                  className={styles.date}
                                  dateTime={notification.created_at || undefined}
                                  title={exact || undefined}
                                >
                                  {relative || exact}
                                </time>
                              )}
                            </div>

                            {notification.description && (
                              <p className={styles.description}>{notification.description}</p>
                            )}

                            {(notification.notifier_name || isUnread || href) && (
                              <div className={styles.itemFooter}>
                                {notification.notifier_name && (
                                  <Badge tone="neutral">{notification.notifier_name}</Badge>
                                )}

                                <div className={styles.itemActions}>
                                  {isUnread && (
                                    <Button
                                      size="sm"
                                      variant="secondary"
                                      disabled={marking}
                                      onClick={() => markRead(notification.id)}
                                    >
                                      {t("notificationsPage.markRead")}
                                    </Button>
                                  )}
                                  {href && (
                                    <Link to={href} className={styles.detailsLink}>
                                      <span>{t("common:action.viewDetails")}</span>
                                      <ChevronRight
                                        size={15}
                                        className={styles.detailsChevron}
                                        aria-hidden="true"
                                      />
                                    </Link>
                                  )}
                                </div>
                              </div>
                            )}
                          </div>
                        </article>
                      );
                    })}
                  </div>
                </section>
              ))}
            </div>
          ) : (
            <div className={styles.statusMessage}>
              <span className={styles.emptyIcon} aria-hidden="true">
                <Bell size={26} />
              </span>
              <h2>{t(emptyTitleKey)}</h2>
              <p>{t(emptyDescriptionKey)}</p>
              {isFiltered && (
                <Button
                  size="sm"
                  variant="secondary"
                  className={styles.emptyResetBtn}
                  onClick={resetFilters}
                >
                  {t("common:action.reset")}
                </Button>
              )}
            </div>
          )}
        </Card>
      )}

      {meta.last_page > 1 && (
        <Pagination
          currentPage={meta.current_page}
          totalPages={meta.last_page}
          onPageChange={changePage}
        />
      )}
    </div>
  );
}
