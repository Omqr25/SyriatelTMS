import { Routes, Route } from "react-router-dom";
import Header from "./components/Header";
import Footer from "./components/Footer";
import Home from "./pages/Home";
import NotFound from "./pages/NotFound";
import About from "./pages/About";
import ApplicationFlow from "./pages/ApplicationFlow";
import Gallery from "./pages/Gallery";
import FAQ from "./pages/FAQPage/FAQPage";
import BellFeedback from "../../feedback/BellFeedback";
import { useTranslation } from "react-i18next";
import ScrollToTop from "./components/ScrollToTop";

export default function App() {
  const { i18n } = useTranslation();
  return (
    <div className="app-shell">
      <ScrollToTop />
      <Header />
      <main>
        <Routes>
          <Route path="/" element={<Home />} />
          <Route path="/about" element={<About />} />
          <Route path="/apply/:step?" element={<ApplicationFlow />} />
          <Route path="/gallery" element={<Gallery />} />
          <Route path="/faq" element={<FAQ />} />
          <Route path="*" element={<NotFound />} />
        </Routes>
      </main>
      <Footer />
      <BellFeedback rtl={i18n.dir() === "rtl"} />
    </div>
  );
}
