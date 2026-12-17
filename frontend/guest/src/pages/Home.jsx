import {
  ArrowRight,
  ArrowLeft,
  GraduationCap,
  Network,
  Rocket,
  UsersRound,
  Target,
} from "lucide-react";
import { Link } from "react-router-dom";
import { useTranslation } from "react-i18next";
import styles from "./Home.module.css";
import { GalleryPreview } from "./Gallery";

const icons = [Network, GraduationCap, Target, UsersRound];

export default function Home() {
  const { t, i18n } = useTranslation();
  const Arrow = i18n.dir() === "rtl" ? ArrowLeft : ArrowRight;
  const benefits = ["real", "mentor", "skills", "career"];
  const faqPreview = t("faq.questions", { returnObjects: true }).slice(0, 3);

  return (
    <>
      <section className={styles.hero}>
        <div className={styles.heroGlow} />
        <div className={styles.grid} />
        <div className={styles.heroInner}>
          <div className={styles.copy}>
            <span className={styles.eyebrow}>
              <span /> {t("hero.eyebrow")}
            </span>
            <h1>
              {t("hero.title1")}
              <br />
              {t("hero.title2")}
              <br />
              <strong>{t("hero.title3")}</strong>
            </h1>
            <p>{t("hero.description")}</p>
            <div className={styles.heroActions}>
              <Link to="/apply/verify" className={styles.primary}>
                {t("hero.cta")} <Arrow size={19} />
              </Link>
              <a href="#benefits" className={styles.secondary}>
                {t("hero.explore")}
              </a>
            </div>
            <div className={styles.stats}>
              <div>
                <b>01</b>
                <span>{t("home.stats.practical")}</span>
              </div>
              <div>
                <b>02</b>
                <span>{t("home.stats.expert")}</span>
              </div>
              <div>
                <b>03</b>
                <span>{t("home.stats.career")}</span>
              </div>
            </div>
          </div>
          <div className={styles.visual} aria-hidden="true">
            <div className={styles.sun} />
            <div className={styles.tower}>
              <i />
              <i />
              <i />
              <i />
            </div>
            <div className={styles.person}>
              <div className={styles.head} />
              <div className={styles.body} />
              <div className={styles.backpack} />
            </div>
            <div className={styles.city}>
              <i />
              <i />
              <i />
              <i />
              <i />
              <i />
              <i />
            </div>
            <div className={styles.arc} />
            <div className={styles.visualBadge}>
              <Rocket size={18} />
              <span>{t("home.badge")}</span>
            </div>
          </div>
        </div>
      </section>

      <section id="benefits" className={styles.benefits}>
        <div className={styles.sectionHead}>
          <div>
            <span className={styles.kicker}>{t("home.brandKicker")}</span>
            <h2>{t("benefits.title")}</h2>
          </div>
          <p>{t("benefits.subtitle")}</p>
        </div>
        <div className={styles.cards}>
          {benefits.map((key, i) => {
            const Icon = icons[i];
            return (
              <article className={styles.card} key={key}>
                <div className={styles.icon}>
                  <Icon size={24} />
                </div>
                <h3>{t(`benefits.${key}.title`)}</h3>
                <p>{t(`benefits.${key}.text`)}</p>
              </article>
            );
          })}
        </div>
      </section>

      <section className={styles.quote}>
        <div>
          <span>“</span>
          <p>{t("quote")}</p>
        </div>
        <Link to="/apply/verify">
          {t("nav.apply")} <Arrow size={17} />
        </Link>
      </section>

      <GalleryPreview />

      <section className={`${styles.quote} ${styles.faqPreview}`} aria-labelledby="home-faq-title">
        <div className={styles.faqBody}>
          <span aria-hidden="true">“</span>
          <div className={styles.faqCopy}>
            <h2 id="home-faq-title">{t("faq.title")} {t("faq.titleAccent")}</h2>
            <ul className={styles.faqQuestions}>
              {faqPreview.map(({ question }) => <li key={question}>{question}</li>)}
            </ul>
          </div>
        </div>
        <Link to="/faq" aria-describedby="home-faq-title">
          {t("faq.showAll")} <Arrow size={17} aria-hidden="true" />
        </Link>
      </section>
    </>
  );
}
