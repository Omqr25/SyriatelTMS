"""Fresh synthetic practicum dossiers. No imports from the matching implementation."""

import random

SEED = 8172039

# Placement briefs. A skill on the wish list is mandatory only when named in the rules.
# ID, title, Arabic title, skills, preferences, seats, grade, year, additional rules.
# fmt: off
_BRIEFS = [
    ("voice", "Artificial intelligence for call routing", "الذكاء الاصطناعي لتوجيه المكالمات",
     "Python,NLP,PyTorch", "Transformers,Whisper", 2, 78, 3, "ai python"),
    ("load", "Machine learning for traffic forecasting", "تعلم الآلة لتوقع حركة الاتصالات",
     "Python,scikit-learn,Time series", "XGBoost,NumPy", 2, 74, 3, "python"),
    ("risk", "Data science for subscriber retention", "علم البيانات للاحتفاظ بالمشتركين",
     "Python,Statistics,SQL", "Pandas,R", 3, 72, 3, "python"),
    ("insight", "Business intelligence and sales analytics", "ذكاء الأعمال وتحليلات المبيعات",
     "SQL,Power BI,Excel", "DAX,Tableau", 4, 65, 2, ""),
    ("tools", "Software engineering for field utilities", "هندسة البرمجيات للأدوات الميدانية",
     "C++,Git,OOP", "Qt,C#", 3, 65, 2, ""),
    ("orders", "Backend service activation", "تفعيل الخدمات في الأنظمة الخلفية",
     "REST,SQL,Java", "Spring Boot,Redis", 4, 68, 3, "onsite"),
    ("portal", "Frontend self service portal", "الواجهات الأمامية لبوابة الخدمة الذاتية",
     "JavaScript,CSS,HTML", "React,Vue", 3, 65, 2, "js"),
    ("handset", "Mobile apps for subscribers", "تطبيقات الهاتف للمشتركين",
     "Android,Kotlin,Flutter", "Swift,Firebase", 3, 67, 2, ""),
    ("rf", "Telecommunications radio planning", "التخطيط الراديوي للاتصالات",
     "LTE,RF,MATLAB", "QGIS,5G", 4, 64, 3, "city onsite"),
    ("ip", "Network engineering and transport", "هندسة الشبكات والنقل",
     "TCP/IP,Cisco,Routing", "OSPF,Wireshark", 4, 66, 2, "city"),
    ("soc", "Cybersecurity operations", "عمليات الأمن السيبراني",
     "Linux,SIEM,Wireshark", "Splunk,Python", 2, 72, 3, "it onsite"),
    ("store", "Database administration", "إدارة قواعد البيانات",
     "SQL,PostgreSQL,Linux", "Oracle,Backup", 3, 70, 3, "onsite"),
    ("release", "DevOps delivery pipelines", "مسارات تسليم البرمجيات في التطوير والعمليات",
     "Git,Docker,CI/CD", "Jenkins,Ansible", 3, 68, 3, ""),
    ("host", "Cloud infrastructure", "البنية التحتية السحابية",
     "Linux,Terraform,AWS", "Kubernetes,OpenStack", 3, 68, 3, "it"),
    ("test", "Quality assurance for billing", "ضمان جودة الفوترة",
     "Testing,SQL,Postman", "Selenium,JUnit", 4, 62, 2, ""),
    ("flow", "Information systems analysis", "تحليل نظم المعلومات",
     "BPMN,UML,SQL", "ERP,Jira", 3, 65, 2, "it"),
    ("desk", "Technical support for branches", "الدعم الفني للفروع",
     "Windows,Networking,Troubleshooting", "Linux,ITIL", 4, 60, 2, "city"),
    ("map", "Geospatial coverage analysis", "التحليل الجغرافي المكاني للتغطية",
     "QGIS,GIS,SQL", "PostGIS,RF", 2, 65, 2, ""),
    ("feed", "Data engineering for usage events", "هندسة البيانات لأحداث الاستخدام",
     "Python,SQL,ETL", "Spark,Kafka", 3, 68, 3, "python"),
    ("design", "User experience and accessibility", "تجربة المستخدم وإمكانية الوصول",
     "Figma,Prototyping,UX", "CSS,Accessibility", 2, 60, 2, ""),
]
# fmt: on

_MAJORS = {"ai": ["Artificial Intelligence", "Machine Learning"], "it": ["Information Technology"]}
_KEYWORDS = {"python": ["Python"], "js": ["JavaScript"]}


def positions():
    jobs = []
    for key, title, brief, skills, preferred, seats, grade, year, extras in _BRIEFS:
        flags = extras.split()
        majors = [term for flag in flags for term in _MAJORS.get(flag, [])]
        keywords = [term for flag in flags for term in _KEYWORDS.get(flag, [])]
        jobs.append(
            {
                "position_id": key,
                "title": title,
                "description": brief,
                "target_majors": majors or ["Computer Science"],
                "required_skills": skills.split(","),
                "preferred_skills": preferred.split(","),
                "min_seats": 1,
                "max_seats": seats,
                "accepted_majors": [],
                "constraints": {
                    "min_gpa": grade,
                    "min_year_of_study": year,
                    "required_majors": majors,
                    "must_have_keywords": keywords,
                    "requires_full_time_commitment": "onsite" in flags,
                    "allowed_cities": ["damascus", "aleppo", "homs", "latakia"] if "city" in flags else [],
                },
            }
        )
    return jobs


# The registrar's wording in each language, separately from the form's literal entry.
_DEGREES = {
    "ai": ("Artificial Intelligence", "الذكاء الاصطناعي"),
    "ml": ("Machine Learning", "تعلم الآلة"),
    "it": ("Information Technology", "تكنولوجيا المعلومات"),
    "ds": ("Data Science", "علم البيانات"),
    "cs": ("Computer Science", "علوم الحاسوب"),
    "se": ("Software Engineering", "هندسة البرمجيات"),
    "tel": ("Telecommunication Engineering", "هندسة الاتصالات"),
    "elec": ("Electronics and Control", "الإلكترونيات والتحكم"),
    "net": ("Computer Networks", "شبكات الحاسوب"),
    "stat": ("Applied Statistics", "الإحصاء التطبيقي"),
    "is": ("Business Information Systems", "نظم معلومات الأعمال"),
    "cart": ("Surveying and Cartography", "المساحة ورسم الخرائط"),
    "art": ("Visual Communication", "الاتصال البصري"),
    "bus": ("Business Administration", "إدارة الأعمال"),
    "math": ("Computational Mathematics", "الرياضيات الحاسوبية"),
    "lit": ("Comparative Literature", "الأدب المقارن"),
    "eco": ("Agricultural Economics", "الاقتصاد الزراعي"),
    "none": ("", ""),
}

# One project per family. English and Arabic statements are authored in pairs.
_PROJECTS = """\
dialect|ai|Python,PyTorch,NLP,Transformers|Tagged dialect words in prepaid balance calls|وسمت كلمات عامية في مكالمات الاستعلام عن الرصيد المسبق
pause|ml|Python,Whisper,NumPy|Measured pauses in voice prompts before transcription|قست فترات الصمت في الرسائل الصوتية قبل تفريغها
parcel|ai|Python,scikit-learn,SQL|Classified parcel complaints and estimated delays by zone|صنفت شكاوى الطرود وقدرت التأخير حسب المنطقة
accent|ai|Python,NLP|Compared recognition errors for spoken street names|قارنت أخطاء التعرف على أسماء الشوارع المنطوقة
intent|ai|Python,PyTorch,Testing|Built a test set for ambiguous roaming requests|أعددت مجموعة اختبار لطلبات التجوال الملتبسة
ferry|stat|Python,Time series,R|Estimated ferry occupancy during holidays|قدرت إشغال العبارات خلال العطل
queue|ml|Python,XGBoost,SQL,Pandas|Forecasted waiting times from service counter tickets|تنبأت بزمن الانتظار من تذاكر مراكز الخدمة
sun|math|Python,NumPy|Fitted rooftop solar output curves by hour|لاءمت منحنيات إنتاج الطاقة الشمسية على الأسطح حسب الساعة
loadcell|elec|Python,scikit-learn,ETL|Cleaned scale readings for a freight volume predictor|نظفت قراءات الموازين للتنبؤ بحجم الشحن
halls|ds|Python,Statistics,Excel|Modeled lecture hall demand around exam dates|نمذجت الطلب على قاعات المحاضرات في موسم الامتحانات
wallet|ds|Python,SQL,Pandas,Statistics|Grouped inactive wallet accounts by last purchase interval|جمعت الحسابات الخاملة للمحفظة حسب المدة منذ آخر شراء
clinic|stat|Python,R,Statistics|Estimated the odds of missed clinic appointments|قدرت احتمال التغيب عن مواعيد العيادة
trial|bus|Python,Excel,Power BI|Compared trial renewals between two bookstore offers|قارنت تجديد الاشتراكات التجريبية بين عرضين لمكتبة
lapse|ml|Python,SQL,XGBoost|Predicted subscription lapses for a sports club|تنبأت بانقطاع الاشتراكات في ناد رياضي
coupon|stat|R,Excel|Checked coupon uptake with a small survey|درست استخدام القسائم باستبيان صغير
kiosk|is|Power BI,SQL,DAX|Summarized prepaid card stock by kiosk and district|لخصت مخزون البطاقات المسبقة الدفع حسب الكشك والحي
returns|bus|Excel,Tableau|Charted seasonal returns for a clothing cooperative|رسمت تغير مرتجعات تعاونية ألبسة باختلاف الموسم
overtime|it|SQL,Excel,BPMN|Traced overtime approvals into a payroll report|تتبعت موافقات العمل الإضافي حتى تقرير الرواتب
warehouse|eco|Excel,Power BI|Compared fruit losses across cold storage sites|قارنت خسائر الفاكهة بين مستودعات التبريد
visit|ds|SQL,ETL,Python,Tableau|Prepared visitor counts and charts from museum entry logs|جهزت أعداد الزوار ورسومها من سجلات دخول المتحف
serial|elec|C++,Qt,Git|Wrote a serial port viewer for weather sensors|كتبت عارض منافذ تسلسلية لحساسات الطقس
badge|cs|C#,OOP,SQL|Created an offline badge printing utility|أنشأت أداة لطباعة البطاقات دون اتصال
diff|se|C++,Git,Testing|Compared firmware configuration files and flagged changes|قارنت ملفات إعداد البرمجيات الثابتة وحددت التغييرات
label|it|Qt,C++|Added barcode previews to a label editor|أضفت معاينة الرموز الشريطية إلى محرر ملصقات
index|cs|Java,OOP,JUnit|Tested a desktop index for archived repair sheets|اختبرت فهرسا مكتبيا لأوراق الصيانة المؤرشفة
refund|se|Java,Spring Boot,REST,SQL|Added refund endpoints with duplicate request handling|أضفت واجهات استرداد المبالغ مع معالجة الطلبات المكررة
locker|cs|REST,Redis,SQL|Reserved shared lockers with expiring access tokens|حجزت خزائن مشتركة برموز دخول محدودة الصلاحية
ticket|it|Java,Postman,Testing|Verified online ticket changes against a service contract|تحققت من تعديلات التذاكر الإلكترونية وفق عقد الخدمة
cart|se|Node.js,JavaScript,REST,React|Connected a shopping basket to a product availability service|ربطت سلة تسوق بخدمة توفر المنتجات
pass|cs|Java,Spring Boot|Implemented commuter pass renewals for a shuttle|نفذت تجديد بطاقات ركاب حافلة نقل
font|art|JavaScript,CSS,Figma,Accessibility|Prototyped resizable text for an account page|صممت نموذجا لنص قابل لتغيير الحجم في صفحة الحساب
tariff|cs|JavaScript,React,HTML,CSS|Built a browser calculator for call bundles|أنشأت حاسبة باقات اتصال تعمل في المتصفح
campus|it|JavaScript,Vue,HTML|Published a campus room booking calendar|نشرت تقويما لحجز قاعات الجامعة
tabs|se|JavaScript,CSS,Testing,Selenium|Automated keyboard navigation checks in a tabbed menu|أتمت فحوص التنقل بلوحة المفاتيح في قائمة مبوبة
recipe|art|HTML,CSS,Figma|Sketched a responsive recipe catalog for tablets|رسمت فهرس وصفات متجاوبا للأجهزة اللوحية
beacon|tel|Kotlin,Android,Bluetooth|Displayed indoor beacon distances on a handset|عرضت مسافات المنارات الداخلية على هاتف
remind|cs|Flutter,Firebase|Sent refill reminders from a pharmacy application|أرسلت تذكيرات بإعادة صرف الدواء من تطبيق صيدلية
passbook|it|Swift,UX,Figma|Tested gestures for a mobile savings ledger|اختبرت الإيماءات لدفتر توفير على الهاتف
meter|se|Android,Kotlin,REST|Uploaded meter photographs from a field application|رفعت صور العدادات من تطبيق ميداني
atlas|cart|Flutter,QGIS,GIS|Cached walking maps for offline use on phones|خزنت خرائط المشي للاستخدام على الهواتف دون اتصال
ridge|tel|LTE,RF,QGIS|Mapped signal loss behind a coastal ridge|رسمت خريطة فقد الإشارة خلف مرتفع ساحلي
beam|elec|MATLAB,RF,5G|Compared antenna beam widths on a bench model|قارنت عروض حزم الهوائيات على نموذج مخبري
tunnel|tel|LTE,Wireshark,RF|Recorded handovers at tunnel entrances|سجلت انتقال الاتصال بين الخلايا عند مداخل الأنفاق
mast|tel|RF,GIS|Surveyed tower locations near industrial buildings|مسحت مواقع الأبراج قرب المباني الصناعية
echo|elec|MATLAB|Simulated echoes in a narrow corridor|حاكيت الصدى في ممر ضيق
ring|net|Cisco,Routing,OSPF|Restored routes after a campus ring link outage|استعدت المسارات بعد انقطاع وصلة في حلقة الجامعة
jitter|tel|Wireshark,TCP/IP,Python|Measured voice packet timing across a lab bridge|قست توقيت حزم الصوت عبر جسر مخبري
branch|it|Cisco,Windows,Networking|Resolved branch printer subnet conflicts|حللت تعارضات الشبكات الفرعية لطابعات الفروع
vlan|net|Routing,Linux,TCP/IP|Separated library terminals into virtual networks|فصلت أجهزة المكتبة في شبكات افتراضية
fiber|tel|OTDR,RF|Measured fiber loss between radio equipment shelters|قست فقد الألياف بين غرف المعدات الراديوية
audit|it|Linux,SIEM,Splunk|Correlated suspicious sign ins with password resets|ربطت عمليات الدخول المريبة بإعادة ضبط كلمات المرور
warning|it|Python,Wireshark,Linux|Sorted gateway alerts by repeated source address|رتبت تنبيهات البوابة حسب تكرار عنوان المصدر
mail|it|SIEM,Networking,Windows|Handled reports of suspicious mail at a service desk|عالجت بلاغات بريد مشبوه في مكتب دعم
badgeaudit|it|Linux,SQL,SIEM|Reviewed after hours access to a records room|راجعت دخول غرفة السجلات بعد الدوام
patch|it|Linux,Ansible,Git|Checked workstation patch compliance after staged updates|فحصت التزام محطات العمل بالتصحيحات بعد تحديثات مرحلية
mirror|cs|SQL,PostgreSQL,Linux,Backup|Restored a mirrored catalog after a storage interruption|استعدت فهرسا مكررا بعد انقطاع التخزين
join|ds|SQL,Oracle,ETL,Python|Reduced join time for nightly inventory imports|خفضت زمن الربط عند استيراد المخزون ليلا
backup|it|Backup,PostgreSQL,Windows|Practised restoring a school registration archive|تدربت على استعادة أرشيف تسجيل مدرسي
lock|se|SQL,Java,REST|Investigated locked reservations during parallel bookings|درست الحجوزات المقفلة عند الحجز المتزامن
schema|cs|SQL,PostgreSQL|Designed tables for veterinary treatment histories|صممت جداول لسجلات العلاج البيطري
build|se|Git,Docker,Jenkins,CI/CD|Packaged nightly builds of a timetable editor|حزمت إصدارات ليلية لمحرر جداول الدوام
rollback|it|Linux,Ansible,Git,Terraform|Rehearsed restoring a previous release on rented servers|تدربت على استعادة إصدار سابق على خوادم مستأجرة
runner|cs|Docker,JUnit,Testing|Ran invoice checks inside disposable containers|شغلت فحوص الفواتير داخل حاويات مؤقتة
version|cs|Git,CI/CD,C++|Generated version stamps for a desktop compiler|ولدت علامات الإصدار لمترجم مكتبي
catalog|it|Jenkins,Docker|Published image tags for a local package repository|نشرت وسوم الصور لمستودع حزم محلي
scale|it|AWS,Terraform,Linux|Scaled virtual servers during course registration|وسعت موارد الخوادم الافتراضية أثناء تسجيل المقررات
tenant|it|OpenStack,Networking,Linux|Separated storage tenants on a private cloud|فصلت مستأجري التخزين في سحابة خاصة
quota|it|Kubernetes,Docker,Git|Assigned compute limits to shared build workers|حددت موارد الحوسبة لعقد البناء المشتركة
bucket|it|AWS,Backup|Scheduled archive transfers to object storage|جدولت نقل الأرشيف إلى مخزن الكائنات
cost|it|AWS,Excel,SQL|Reported idle virtual machine costs by department|أعددت تقرير تكاليف الآلات الافتراضية الخاملة حسب القسم
round|stat|Testing,SQL,Excel|Checked rounding at billing period boundaries|فحصت التقريب عند حدود فترات الفوترة
cancel|se|Postman,REST,JUnit,Java|Verified duplicate cancellation requests for a booking service|تحققت من طلبات الإلغاء المكررة لخدمة حجز
expiry|cs|Selenium,JavaScript,HTML|Exercised expiry dates on an online payment form|جربت تواريخ الانتهاء في نموذج دفع إلكتروني
weekend|bus|Testing,Jira|Documented weekend discount calculation defects|وثقت أخطاء حساب خصومات نهاية الأسبوع
locale|it|Testing,Kotlin,Android|Compared currency formatting across mobile locales|قارنت تنسيقات العملات بين اللغات على الهاتف
stock|it|BPMN,ERP,SQL|Diagrammed stock transfers between service centers|رسمت مخطط نقل المخزون بين مراكز الخدمة
grant|it|UML,Jira|Gathered requirements for a scholarship approval queue|جمعت متطلبات قائمة انتظار موافقات المنح الدراسية
permit|it|BPMN,SQL,Power BI|Tracked building permit signoffs in a monthly dashboard|تتبعت اعتمادات رخص البناء في لوحة شهرية
roster|it|ERP,Testing|Checked replacement staff workflows in a scheduling system|راجعت إجراءات الموظفين البدلاء في نظام جدولة
vendor|is|UML,Excel,SQL|Modeled vendor onboarding and summarized missing forms|نمذجت تسجيل الموردين ولخصت النماذج الناقصة
headset|it|Windows,Troubleshooting,ITIL|Resolved headset issues for reception staff|عالجت مشاكل سماعات موظفي الاستقبال
driver|cs|Windows,Linux|Installed scanner drivers on shared machines|ثبتت برامج تشغيل الماسحات على أجهزة مشتركة
wire|net|Networking,TCP/IP,Cisco|Traced dropped connections to faulty patch cables|تتبعت انقطاع الاتصال حتى كابلات ربط معطلة
print|it|Troubleshooting,Windows|Cleared stalled print queues in a student lab|عالجت توقف طوابير الطباعة في مختبر طلابي
buffer|cart|QGIS,PostGIS,SQL|Drew walking distance zones around sales points|رسمت نطاقات مسافات المشي حول نقاط البيع
bridge|tel|GIS,RF,QGIS|Compared bridge crossing coverage on both riverbanks|قارنت تغطية معبر جسر على ضفتي النهر
parcelmap|cart|GIS,PostGIS,PostgreSQL|Indexed land parcel boundaries for fast map queries|فهرست حدود قطع الأراضي لتسريع استعلامات الخرائط
clinicmap|cart|QGIS,Excel|Plotted rural clinic access roads|رسمت طرق الوصول إلى العيادات الريفية
vector|cs|Python,ETL,SQL,GIS|Converted bus stop coordinates into spatial records|حولت إحداثيات مواقف الحافلات إلى سجلات مكانية
batch|ds|Python,ETL,Spark,SQL|Loaded late usage batches into daily partitions|حملت دفعات الاستخدام المتأخرة في أقسام يومية
drift|cs|Python,Kafka,Testing|Detected format changes in a live shipment feed|رصدت تغيرات التنسيق في تدفق بيانات الشحن المباشر
dedup|math|Python,Pandas,SQL|Merged duplicate attendance events before reporting|دمجت أحداث الحضور المكررة قبل إعداد التقارير
lake|it|Python,AWS,Linux,ETL|Moved sensor files to cloud storage by collection date|نقلت ملفات الحساسات إلى التخزين السحابي حسب تاريخ الجمع
clock|ml|Python,NumPy,Time series|Aligned timestamps from several temperature probes|وحدت التوقيت بين عدة مجسات حرارة
contrast|art|Figma,UX,Accessibility|Checked contrast on a prototype payment receipt|فحصت التباين في نموذج إيصال دفع
prompt|lit|Prototyping,UX|Tested clearer wording for account recovery prompts|اختبرت صياغة أوضح لرسائل استعادة الحساب
reader|it|JavaScript,HTML,Accessibility|Evaluated screen reader navigation on a registration site|قيمت التنقل بقارئ الشاشة في موقع تسجيل
seed|eco|Botany|Sorted seed varieties in a greenhouse|صنفت أصناف البذور في بيت زجاجي
poem|none|Prosody|Annotated rhythm in a collection of poems|شرحت الإيقاع في مجموعة قصائد
clay|art|Ceramics|Mixed glazes for a pottery workshop|خلطت الطلاءات لورشة فخار"""

# Disclosures on the application form. Unknown spellings need documentary confirmation.
_ENTRIES = {
    "dialect": "AI",
    "pause": "ML",
    "parcel": "A.I.",
    "accent": "AIX",
    "warning": "ICT-S",
    "badgeaudit": "IT",
    "grant": "InfoTech Studies",
    "quota": "تقنيات المعلومات",
    "lake": "IT",
    "patch": "IT",
    "bucket": "",
    "campus": "IT",
    "audit": "تكنولوجيا المعلومات",
    "sun": "CMX",
}
_SKILL_ENTRIES = {
    "dialect": "بايثون",
    "pause": "لغة بايثون",
    "parcel": "Python programming language",
    "queue": "Py3",
    "font": "JS",
    "tariff": "جافا سكريبت",
    "tabs": "ECMAScript",
    "clock": "Py",
    "wallet": "بايثون",
    "reader": "JS",
}
_CERTS = {
    "ring": "CCNA",
    "scale": "AWS Cloud Practitioner",
    "expiry": "ISTQB Foundation",
    "headset": "ITIL Foundation",
    "kiosk": "PL-300",
    "branch": "CCNA",
}
_EXPERIENCE = [
    ("Two weeks shadowing a supervisor", "أسبوعان في متابعة مشرف"),
    ("One term as a lab assistant", "فصل دراسي واحد في مساعدة فريق المختبر"),
    ("Six months in a student cooperative", "ستة أشهر ضمن تعاونية طلابية"),
    ("Four weeks of summer training", "أربعة أسابيع من التدريب الصيفي"),
    ("Eight months on a part time contract", "ثمانية أشهر بعقد بدوام جزئي"),
    ("Three months coordinating a student team", "ثلاثة أشهر في تنسيق فريق طلابي"),
]


_LANGUAGES = (["Arabic", "English"], ["العربية", "الإنجليزية"])
_COMPLETENESS = {
    "skills": 0.20,
    "experience_summary": 0.25,
    "education_summary": 0.20,
    "projects_summary": 0.15,
    "certifications": 0.10,
    "languages": 0.10,
}


def cohort():
    rng = random.Random(SEED)
    languages = ["en"] * 40 + ["ar"] * 30 + ["mixed"] * 30
    layouts = ["single", "columns", "table"] * 28 + ["sparse"] * 10 + ["scan"] * 6
    projects = _PROJECTS.splitlines()
    for values in (languages, layouts, projects):
        rng.shuffle(values)
    cases = []
    for i, (line, language, layout) in enumerate(zip(projects, languages, layouts, strict=True)):
        name, degree, tools, en, ar = line.split("|")
        key = f"practicum-8c-{i + 1:03}"
        skills = tools.split(",")
        education = _DEGREES[degree]
        entry = _ENTRIES.get(name, education[int(language == "ar")])
        form = [
            _SKILL_ENTRIES.get(name, skill) if skill in ("Python", "JavaScript") else skill
            for skill in skills
        ]
        gpa = rng.randint(78, 96)
        if name in {"coupon", "label", "pass", "echo", "catalog", "clinicmap"}:
            gpa = rng.randint(51, 59)
        if name in {"contrast", "headset", "prompt", "print"}:
            gpa = rng.choice([62, 65, 67, 68])
        if name in {"returns", "recipe", "poem", "warehouse"}:
            gpa = 65
        if name in {
            "schema",
            "vlan",
            "atlas",
            "runner",
            "seed",
            "wire",
            "buffer",
            "font",
            "beam",
            "driver",
            "passbook",
            "roster",
            "vendor",
            "lock",
            "stock",
        }:
            gpa = rng.randint(70, 76)
        if name in {"sun", "jitter", "bucket", "tabs"}:
            gpa = None
        year = rng.choice([3, 4, 5])
        if name in {"badge", "returns", "campus", "beacon", "poem", "recipe", "font", "seed", "wire"}:
            year = 2
        if name in {"halls", "remind", "print", "weekend"}:
            year = 1
        if name in {"queue", "audit", "roster", "clock"}:
            year = None
        city = rng.choice(["damascus", "aleppo", "homs", "latakia"])
        if name in {"mast", "locker", "kiosk", "mail", "build"}:
            city = "hama"
        if name in {"fiber", "headset", "lapse"}:
            city = None
        commitment = name not in {"ticket", "mast", "join", "mail", "atlas", "locker"}
        if name in {"refund", "patch", "lock"}:
            commitment = None
        metadata = {
            "candidate_id": key,
            "major": entry,
            "technical_skills": form,
            "city": city,
            "gpa": gpa,
            "year_of_study": year,
            "full_time_commitment": commitment,
        }
        duration = rng.choice(_EXPERIENCE) if layout != "sparse" and i % 4 else ("", "")
        variants = {}
        for lang in ("en", "ar", "mixed"):
            truth = {
                "skills": skills.copy(),
                "projects_summary": ar if lang == "ar" or (lang == "mixed" and not education[0]) else en,
                "education_summary": education[int(lang != "en")],
                "experience_summary": duration[int(lang != "en")],
                "certifications": [_CERTS[name]] if name in _CERTS else [],
                "languages": _LANGUAGES[int(lang == "ar")].copy()
                if i % 4 == 1 and layout != "sparse"
                else [],
            }
            truth["cv_completeness_score"] = round(
                sum(weight for field, weight in _COMPLETENESS.items() if truth[field]), 2
            )
            variants[lang] = {"metadata": {**metadata, "technical_skills": form.copy()}, "parsed_cv": truth}
        cases.append(
            {
                "id": key,
                "family": name,
                "language": language,
                "layout": layout,
                "extension": "pdf" if layout == "scan" or i % 2 else "docx",
                "variants": variants,
            }
        )
    validate_translations(cases)
    return cases


def validate_translations(cases):
    """Check all variants against the paired source material before document rendering."""
    projects = {row[0]: row[1:] for row in (line.split("|") for line in _PROJECTS.splitlines())}
    if len(cases) != len(projects) or {c["family"] for c in cases} != projects.keys():
        raise ValueError("Missing or repeated scenario")
    for case in cases:
        name = case["family"]
        degree, tools, en, ar = projects[name]
        variants = case["variants"]
        cvs = [variants[lang]["parsed_cv"] for lang in ("en", "ar", "mixed")]
        english, arabic, mixed = cvs
        formal = variants["en"]["metadata"]
        if any(v["metadata"] != formal for v in variants.values()) or any(
            cv["skills"] != tools.split(",")
            or cv["certifications"] != ([_CERTS[name]] if name in _CERTS else [])
            or cv["cv_completeness_score"] != english["cv_completeness_score"]
            for cv in cvs
        ):
            raise ValueError(f"{name} lost paired evidence")
        durations = english["experience_summary"], arabic["experience_summary"]
        if (
            durations not in [*_EXPERIENCE, ("", "")]
            or (english["languages"], arabic["languages"]) not in (_LANGUAGES, ([], []))
            or mixed["languages"] != english["languages"]
            or (english["education_summary"], arabic["education_summary"]) != _DEGREES[degree]
            or (english["projects_summary"], arabic["projects_summary"]) != (en, ar)
            or not en.isascii()
            or ar.isascii()
            or mixed["education_summary"] != arabic["education_summary"]
            or mixed["experience_summary"] != arabic["experience_summary"]
            or mixed["projects_summary"] != (en if arabic["education_summary"] else ar)
        ):
            raise ValueError(f"{name} mismatched bilingual source units")
    return {"paired_projects": len(projects), "variants": 3 * len(cases)}


# Synthetic fit judgements from project subject and depth. These lists include alternatives
# but exclude placements barred by a known failure or an unsuccessful evidence request.
_FIT = {
    "voice": "dialect pause parcel accent intent",
    "load": "parcel ferry queue loadcell lapse clock",
    "risk": "queue wallet clinic trial lapse",
    "insight": "trial kiosk returns overtime warehouse visit cost round permit vendor dedup",
    "tools": "serial badge diff index version",
    "orders": "refund cart meter lock cancel",
    "portal": "cart font tariff campus tabs expiry reader",
    "handset": "beacon passbook meter atlas locale",
    "rf": "ridge beam tunnel fiber bridge",
    "ip": "tunnel ring jitter branch vlan fiber tenant wire",
    "soc": "audit warning badgeaudit patch",
    "store": "mirror backup lock parcelmap schema",
    "release": "patch build rollback runner version quota",
    "host": "rollback scale tenant quota bucket cost lake",
    "test": "intent diff index ticket tabs runner round cancel expiry locale roster drift",
    "flow": "overtime stock grant permit roster",
    "desk": "branch backup headset driver wire",
    "map": "atlas ridge mast buffer bridge parcelmap vector",
    "feed": "loadcell visit join vector batch drift dedup lake clock",
    "design": "contrast prompt recipe font reader passbook",
}
_NO_FIT = {
    "grade": "coupon label pass echo catalog clinicmap",
    "year": "halls remind print weekend",
    "unverified": "sun",
    "commitment_or_city": "locker mail",
    "outside_specialties": "seed poem clay",
}

# Facts held by the scripted reviewer, never added to matcher inputs. Missing ordinary
# records are verified against the scenario except one unreturned transcript.
_CONFIRMED = {
    "Artificial Intelligence": {"accent"},
    "Information Technology": {"warning", "grant", "quota", "bucket"},
    "Python": {"queue", "clock"},
    "JavaScript": {"tabs"},
}


def _reference_pair(case, job):
    name = case["family"]
    data = case["variants"]["en"]["metadata"]
    req = job["constraints"]
    rules, resolutions, aliases, unknown = {}, {}, [], []

    def record(rule, evidence, passes):
        rules[rule] = "needs_review" if evidence is None else "eligible" if passes else "ineligible"

    for field in ("gpa", "year_of_study"):
        rule = "min_" + field
        value = data[field]
        record(rule, value, value is not None and value >= req[rule])
    if req["allowed_cities"]:
        record("allowed_cities", data["city"], data["city"] in req["allowed_cities"])
    if req["requires_full_time_commitment"]:
        record("requires_full_time_commitment", data["full_time_commitment"], data["full_time_commitment"])

    def terminology(rule, direct, approved, unfamiliar):
        rules[rule] = "eligible" if direct or approved else "needs_review"
        if approved and not direct:
            aliases.append(rule)
        if unfamiliar:
            unknown.append(rule)

    majors = req["required_majors"]
    if majors:
        major = data["major"]
        synonyms = (
            {"IT", "تكنولوجيا المعلومات"}
            if "Information Technology" in majors
            else {"AI", "A.I.", "ML", "الذكاء الاصطناعي", "تعلم الآلة"}
        )
        terminology(
            "required_majors",
            major in majors,
            major in synonyms,
            major in {"AIX", "ICT-S", "InfoTech Studies", "تقنيات المعلومات", "CMX"},
        )
    if req["must_have_keywords"]:
        (keyword,) = req["must_have_keywords"]
        skills = data["technical_skills"]
        synonyms = (
            {"JS", "جافا سكريبت"}
            if keyword == "JavaScript"
            else {"بايثون", "لغة بايثون", "Python programming language"}
        )
        terminology(
            "must_have_keywords",
            keyword in skills,
            bool(synonyms.intersection(skills)),
            name in _CONFIRMED[keyword],
        )
    state = next((s for s in ("ineligible", "needs_review") if s in rules.values()), "eligible")
    if state == "needs_review":
        for rule, value in rules.items():
            if value != "needs_review":
                continue
            if rule in ("required_majors", "must_have_keywords"):
                approved = any(name in _CONFIRMED.get(term, ()) for term in req[rule])
            else:
                approved = name != "sun"
            resolutions[rule] = "approved" if approved else "declined"
    return {
        "state": state,
        "rules": rules,
        "resolutions": resolutions,
        "aliases": aliases,
        "unknown": unknown,
    }


def references(cases, jobs):
    labels = {}
    for case in cases:
        name = case["family"]
        pairs = {job["position_id"]: _reference_pair(case, job) for job in jobs}
        acceptable = [pid for pid, projects in _FIT.items() if name in projects.split()]
        admissible = [
            pid
            for pid, pair in pairs.items()
            if pair["state"] != "ineligible" and "declined" not in pair["resolutions"].values()
        ]
        reason = next((why for why, names in _NO_FIT.items() if name in names.split()), None)
        assert bool(acceptable) != bool(reason), name
        assert set(acceptable) <= set(admissible), (name, set(acceptable) - set(admissible))
        labels[case["id"]] = {
            "acceptable": acceptable,
            "unacceptable": [k for k in pairs if k not in acceptable],
            "nonplacement": reason,
            "admissible": admissible,
            "pairs": pairs,
            "extraction_status": "needs_ocr" if case["layout"] == "scan" else "completed",
        }
    return labels
