# پیش‌نویس تأیید دامنهٔ MVP پایهٔ حسابداری

تسک: `P0-06`
تاریخ: ۲۰۲۶-۱۲-۰۱
وضعیت: **پیش‌نویس — تأییدنشده**
تأییدکننده: مالک محصول
خروجی بعدی: پس از تأیید، شروع `C01` در فاز ۱

> این سند پیش‌نویس تصمیم است، نه تأیید. تا زمانی که مالک محصول موارد مشخص‌شده را امضا نکند:
>
> - `P0-06` در برنامهٔ اجرایی تیک نمی‌خورد.
> - دامنهٔ MVP «تأییدشده» اعلام نمی‌شود.
> - کدنویسی فاز ۱ یا ورود به `C01` شروع نمی‌شود.
> - هیچ migration، Seeder یا تغییر دادهٔ واقعی انجام نمی‌شود.

---

## ۱. هدف این سند

این سند تصمیم نهایی محصول دربارهٔ موارد زیر را ثبت می‌کند:

1. چه قابلیت‌هایی داخل MVP پایه هستند.
2. چه قابلیت‌هایی خارج از MVP هستند.
3. مدل استقرار MVP چیست و چه تفاوتی با SaaS آینده دارد.
4. تصمیم‌های معماری `P0-01` تا `P0-05` تأیید می‌شوند یا نیاز به اصلاح دارند.
5. ریسک‌ها و blockerهای داده با چه تصمیمی مدیریت می‌شوند.
6. شرایط ورود به فاز ۱ چیست.
7. چه کسی و با چه معیاری نسخهٔ ۱ را تأیید می‌کند.

مراجع:

- `.codex/MVP-DOMAIN-MODEL-AND-ERD.md`
- `.codex/MVP-CODING-ACCOUNT-PACK-AND-POSTING-MATRIX.md`
- `.codex/MVP-DIMENSION-PARTY-ROLE-AND-SETTLEMENT-CONTRACTS.md`
- `.codex/MVP-MODULE-RBAC-AND-DYNAMIC-MENU-CONTRACTS.md`
- `.codex/MVP-MIGRATION-AND-OPENING-PLAN.md`
- `.codex/MVP-BASE-IMPLEMENTATION-PLAN.md`
- `.codex/PROJECT-CONTEXT.md`
- `.codex/project-audit-and-roadmap.md`

---

## ۲. تصمیم قطعی مدل استقرار MVP

### ۲.۱ MVP

- MVP یک **نصب مستقل نرم‌افزار** است.
- هر نصب یک شرکت/فروشگاه و **یک دیتابیس مستقل** دارد.
- عملیات MVP تک‌فروشگاهی و تک‌شعبه‌ای است؛ Branch فنی پیش‌فرض حفظ می‌شود.
- `store_id` و `branch_id` برای سازگاری آینده حفظ می‌شوند.
- هیچ control plane مرکزی، حساب مشتری، پنل مدیریت tenant یا provisioning خودکار در MVP وجود ندارد.
- نصب و migration با اپراتور/CI انجام می‌شود.

### ۲.۲ خارج از MVP — فاز آیندهٔ SaaS

موارد زیر **خارج از MVP** هستند و صرفاً سازگاری معماری برای آن‌ها حفظ می‌شود:

- فروش اکانت و اشتراک
- Multi-Tenancy اشتراکی
- Central Database و مدیریت دیتابیس مشتریان
- subdomain و resolve tenant
- provisioning خودکار tenant
- plan/subscription/billing
- پنل مدیر مرکزی
- tenant-aware session/cache/queue/file/log
- migration rollout چند tenant
- انتقال خودکار دادهٔ مشتریان بین دیتابیس‌ها

### ۲.۳ قاعدهٔ سازگاری معماری

- `tenant_id` به جداول دامنه اضافه نمی‌شود.
- `store_id` جای `tenant_id` نیست؛ Store مرز کسب‌وکار است، نه مرز tenant.
- ساختار Store/Branch/FiscalYear/Period، migrationهای additive و service boundaries طوری حفظ می‌شوند که SaaS آینده بدون fork کردن core قابل افزودن باشد.
- هرگونه تصمیم درباره Central DB، دامنه، provisioning یا billing در فاز SaaS جداگانه طراحی می‌شود.

---

## ۳. دامنهٔ داخل MVP

### ۳.۱ زیرساخت و هستهٔ حسابداری

- نصب مستقل و first-run امن
- Store، Branch فنی، Warehouse، FiscalYear، AccountingPeriod و DocumentSequence
- درخت حساب Group/Subsidiary، Coding چهاررقمی و Account Pack پایه
- Account Mapping قابل تنظیم و Mapping Snapshot
- JournalEntry/JournalEntryLine، سند متوازن، سند دستی، Opening، Closing و Reversal
- قفل دوره/سال، Audit، Idempotency و Outbox
- Currency پایه، نرخ تاریخی، مبلغ اصلی/پایه و realized FX
- Dimension شامل Party، Cost Center، Profit Center، Project، Treasury Account و Warehouse

### ۳.۲ طرف‌حساب و اطلاعات پایه

- Party هویت واحد
- Customer/Supplier به‌عنوان Role/Profile
- چند نقش برای یک Party
- Snapshot هویت و Role در سند نهایی
- کالا، خدمت و کالای غیرانباری
- دسته، تنوع، بارکد، قیمت، Unit Registry و تبدیل پایه
- Batch، Serial، FEFO و هشدار انقضا
- انبار و موجودی پایه

### ۳.۳ خرید، فروش و مرجوعی

- پیش‌فاکتور و تبدیل به فاکتور
- فاکتور خرید و فروش
- فاکتور نقدی/نسیه و POS پایه
- تخفیف ردیف/فاکتور در سطح پایه
- مالیات پایه و VAT snapshot
- COGS و ارزش‌گذاری میانگین موزون متحرک
- مرجوعی کامل/جزئی خرید و فروش
- Refund و اعتبار مشتری/تأمین‌کننده
- Opening AR/AP و تسویه مرتبط

### ۳.۴ خزانه‌داری

- صندوق، بانک، کارت و TreasuryAccount
- دریافت و پرداخت، از جمله on-account
- Advance دریافت/پرداخت
- Allocation مستقیم، On-account Application و Advance Application
- Netting واقعی AR/AP و Customer/Supplier Advance
- Transfer بین صندوق/بانک
- Expense، Other Income و Capital Contribution/Withdrawal
- چک دریافتی/پرداختنی، وصول، خرج، برگشت و ابطال کنترل‌شده
- ReturnRefund
- مغایرت‌گیری بانکی پایه
- Cash Flow، Treasury Balance و تطبیق GL

### ۳.۵ انبار و Opening

- InventoryMovement به‌عنوان منبع حقیقت
- موجودی، انتقال و شمارش
- تعدیل مازاد/کسری
- Opening GL/AR/AP/Treasury
- Opening Inventory
- Branch Inception و Warehouse Inception
- Zero Opening
- یکپارچگی Opening Batch/Line و JE

### ۳.۶ گزارش‌ها و اسناد

- دفتر روزنامه، دفتر معین، تراز آزمایشی، سود و زیان و ترازنامه
- کاردکس، Aging، صورتحساب و گزارش فروش/خرید
- گزارش VAT خرید/فروش
- Cash Flow و دفتر کل
- CSV/XLSX/PDF و چاپ مرورگری
- فاکتور A4/A5 و حرارتی از مرورگر
- Audit Log و گزارش فعالیت شخصی

### ۳.۷ Module، RBAC و Menu

- Module Engine پایه
- Manifest، Provider، Lifecycle، Dependency و Migration Ledger
- Module Guard و fail-closed
- Permission/Role/UserRole با Scope
- Route/Policy/Service/SQL enforcement
- منوی پویا برای sidebar/topbar/quick_actions/settings
- حفظ داده و سند پس از disable/retire

### ۳.۸ مهاجرت و استقرار

- Expand/Backfill/Dual-write/Switch/Contract
- مهاجرت دادهٔ فعلی با provenance و بدون جعل تاریخ/Audit
- Opening تاریخی به‌صورت `legacy_compatibility`
- Backup/restore و rollback drill
- Parity Gate
- پذیرش دستی Chrome/Firefox

---

## ۴. خارج از MVP

موارد زیر در MVP ساخته نمی‌شوند:

### ۴.۱ چاپ و صندوق مستقل

- Print Agent و بازطراحی آن
- صندوق مستقل ویندوز/لینوکس/مک
- مدیریت پرینتر روی سرور
- نمایش فاکتورهای شیفت در اپلیکیشن مستقل
- چاپ لیبل و بارکد به‌عنوان قابلیت کامل
- اتصال مستقیم کارت‌خوان، ترازو، بارکدخوان و لیبل‌زن

### ۴.۲ فاکتور و سربرگ

- طراح قالب فاکتور
- سربرگ‌ساز
- موتور فاکتور سفارشی
- طراحی بصری قالب‌های چاپ
- فقط قرارداد extensibility حفظ می‌شود؛ UI/engine/designer ساخته نمی‌شود.

### ۴.۳ صنف و ماژول‌های تخصصی

- Industry Pack پوشاک
- Industry Pack مواد غذایی
- Industry Pack لوازم یدکی
- Industry Pack موبایل
- Industry Pack داروخانه
- حقوق و دستمزد
- دارایی ثابت و استهلاک
- تولید و BOM
- پیمانکاری
- CRM، باشگاه مشتریان، بودجه و مراکز هزینه پیشرفته

### ۴.۴ SaaS و مدل تجاری

- فروش اکانت
- Multi-Tenancy اشتراکی
- Central Database
- provisioning خودکار
- subdomain
- plan/subscription/billing
- پنل مدیر مرکزی
- مدیریت خودکار دیتابیس مشتریان
- migration rollout چند tenant

### ۴.۵ یکپارچگی و قابلیت‌های پیشرفته

- سامانهٔ مؤدیان
- مارکت‌پلیس و فروشگاه آنلاین
- درگاه پرداخت و پلنت
- پیامک
- API عمومی
- گزارش‌های BI و تحلیل پیشرفته
- تخفیف پلکانی/شرطی/مشتری
- اقساط
- پورسانت
- ضمانت و خدمات پس از فروش
- Bundle و کالای مرکب
- چندشعبه‌ای کامل و انتخاب شعبه در UI
- ارز پیشرفته و revaluation

> صرفاً سازگاری معماری و قراردادهای داده برای این موارد حفظ می‌شود؛ پیاده‌سازی آن‌ها در MVP نیست.

---

## ۵. تأیید تصمیم‌های معماری P0-01 تا P0-05

| تصمیم | موضوع | وضعیت پیش‌نویس | تأیید مالک |
|---|---|---|---|
| P0-01 | ERD و مدل دامنه | آمادهٔ بررسی | ⬜ |
| P0-02 | Coding، Account Pack و ماتریس ثبت | آمادهٔ بررسی | ⬜ |
| P0-03 | Dimension، Party Role و قرارداد تسویه | آمادهٔ بررسی | ⬜ |
| P0-04 | Module، RBAC و Menu | آمادهٔ بررسی | ⬜ |
| P0-05 | مهاجرت و Opening | آمادهٔ بررسی | ⬜ |

تصمیم‌های کلیدی که تأیید آن‌ها لازم است:

1. Coding چهاررقمی و حفظ کدهای تاریخی.
2. Account Pack پایه `BASE_IR@1.0.0` با ۴۱ حساب و ۳۷ mapping.
3. Party هویت واحد و Roleهای قابل توسعه.
4. Dimension عمومی برای Party/Warehouse/Treasury/Cost/Profit/Project.
5. Treasury Document یکپارچه و تفکیک on-account از advance.
6. realized FX و گرد کردن ارز جدا.
7. Opening Batch یکپارچه و Opening تاریخی `legacy_compatibility`.
8. Module/RBAC/Menu به‌عنوان زیرساخت Core.
9. مهاجرت Expand/Backfill/Dual-write/Switch/Contract.
10. MVP مستقل تک‌دیتابیس و خارج بودن SaaS.

---

## ۶. ریسک‌ها و Blockerهای داده

این موارد از Preflight محلی P0-05 آمده‌اند. تصمیم پیشنهادی، **پیشنهاد** است و تأیید نهایی با مالک محصول است.

| ID | ریسک | شدت | تصمیم پیشنهادی | مالک | وضعیت |
|---|---|---|---|---|---|
| D-01 | صندوق `CASH` منفی ۳۱۲٬۶۵۰٬۰۰۰ | Critical | بررسی شاهد پرداخت‌ها؛ اصلاح با reversal پرداخت اشتباه، آورده/قرض با سند، Opening اصلاحی یا quarantine. JE جعلی ممنوع. | مالی/محصول | باز |
| D-02 | AR یک Party منفی ۹٬۳۵۰٬۰۰۰ | High | انتخاب بین refund، on-account/advance، یا netting با AP؛ بدون اصلاح خودکار. | مالی/محصول | باز |
| D-03 | Party snapshot ناقص در چند JE/سند | High | backfill از Audit/سند؛ نبود شاهد → `legacy_current` یا quarantine. | مالی/داده | باز |
| D-04 | Cost snapshot ناقص دو ردیف انباری | High | پر کردن از Movement با Audit؛ بازمحاسبهٔ حدسی ممنوع. | مالی/انبار | باز |
| D-05 | حساب‌های `4104`, `5107`, `5108` غایب | High / go-live blocker | Pack Additive apply؛ تغییر کد/ID موجود ممنوع. | فنی/مالی | باز |
| D-06 | Branch 2 بدون Treasury/JE؛ Branch 1 بدون صندوق default | Medium | Branch 2 disable یا Opening صریح؛ default صندوق اصلاح شود. | عملیات | باز |
| D-07 | POS Session باز | Medium | قبل از Cutover بسته یا carry-over صریح با Audit. | عملیات | باز |
| D-08 | `posted_by` هفت JE خالی | Medium | null با label `legacy_actor_unknown`؛ بازسازی فقط با شاهد. | مالی/Audit | باز |
| D-09 | دو Party فردی بدون `national_id` | Medium | تکمیل یا استثنای صریح قبل از unique/required. | داده | باز |
| D-10 | سایر invariantها در baseline پاک | — | queryها روی clone واقعی دوباره اجرا شوند. | فنی | باز |

### ۶.۱ Gate داده

- D-01 تا D-05 باید قبل از O02/Cutover تصمیم و ثبت شوند.
- D-06 و D-07 باید قبل از Switch وضعیت عملیاتی مشخص داشته باشند.
- D-08 و D-09 می‌توانند با exception مکتوب مدیریت شوند، اما نه با جعل داده.
- هیچ‌کدام با JE دوم، ویرایش مستقیم GL یا حدس داده بسته نمی‌شوند.
- P0-06 می‌تواند دامنه را تأیید کند، اما **O02 بدون تصمیم D-01 تا D-05 شروع نمی‌شود**.

---

## ۷. موارد نیازمند تصمیم مالک محصول

| ID | سؤال تصمیم | گزینه‌ها | پیشنهاد |
|---|---|---|---|
| PD-01 | آیا دامنهٔ داخل/خارج MVP در بخش ۳ و ۴ تأیید می‌شود؟ | تأیید / اصلاح / رد | تأیید با اصلاحات مکتوب |
| PD-02 | آیا MVP مستقل تک‌دیتابیس است و SaaS خارج است؟ | تأیید / اصلاح | تأیید |
| PD-03 | آیا P0-01 تا P0-05 تأیید می‌شوند؟ | تأیید / تأیید مشروط / رد | تأیید مشروط به تصمیم‌های داده |
| PD-04 | D-01 صندوق منفی چگونه اصلاح شود؟ | reversal / آورده-قرض / Opening / quarantine | بررسی شاهد و انتخاب مالی |
| PD-05 | D-02 AR منفی چگونه تسویه شود؟ | refund / on-account / netting / quarantine | انتخاب مالی با شاهد |
| PD-06 | D-05 حساب‌های غایب چگونه اضافه شوند؟ | Pack Additive / دستی / تعویق | Pack Additive |
| PD-07 | Branch 2 در MVP چه وضعی داشته باشد؟ | disable / Opening / حذف از عملیات | disable یا Opening صریح |
| PD-08 | POS Session باز چگونه مدیریت شود؟ | close / carry-over / quarantine | close یا carry-over مستند |
| PD-09 | آستانهٔ پذیرش نسخهٔ ۱ چیست؟ | checklist فعلی / سخت‌گیرانه‌تر | checklist فعلی |
| PD-10 | مسئول تست Chrome/Firefox و چاپگر چیست؟ | کاربر / تیم فنی | کاربر برای پذیرش نهایی |
| PD-11 | آیا چندشعبه‌ای در MVP فقط schema compatibility است؟ | بله / خیر | بله |
| PD-12 | آیا Module/RBAC/Menu در MVP پایه‌اند؟ | بله / خیر | بله |

---

## ۸. معیار پذیرش MVP

MVP زمانی قابل انتشار است که:

1. نصب مستقل از مسیر first-run انجام شود.
2. چرخهٔ کامل خرید، فروش، دریافت، پرداخت، مرجوعی، شمارش و بستن دوره اجرا شود.
3. گزارش‌های مالی با GL و اسناد تطبیق داشته باشند.
4. موجودی، Batch/Serial، COGS و Opening بدون اختلاف GL/Subledger باشند.
5. تست‌های هم‌زمانی روی MySQL/MariaDB سبز باشند.
6. CI، Pint، PHPStan، TypeScript، lint و build سبز باشند.
7. بررسی امنیتی مستقل انجام و ایرادهای بحرانی بسته شده باشند.
8. Backup/restore و rollback روی محیط production-like آزموده شوند.
9. UI دسکتاپ/موبایل و چاپگرها به‌صورت دستی پذیرش شوند.
10. scheduler، queue worker و monitoring در deployment فعال باشند.
11. P0-06 تأیید شده و تصمیم‌های D-01 تا D-05 ثبت شده باشند.

---

## ۹. شرایط ورود به فاز ۱

تا قبل از تأیید P0-06:

- هیچ کد اجرایی نوشته نمی‌شود.
- هیچ migration یا Seeder اجرا نمی‌شود.
- `C01` شروع نمی‌شود.
- تغییر schema یا data production انجام نمی‌شود.
- فقط مستندات و تصمیم‌ها تکمیل می‌شوند.

پس از تأیید:

1. P0-06 در `.codex/MVP-BASE-IMPLEMENTATION-PLAN.md` به ✅ تغییر می‌کند.
2. تصمیم‌های PD-01 تا PD-12 در همین سند ثبت می‌شوند.
3. مالک محصول تاریخ و نام تأییدکننده را ثبت می‌کند.
4. نقطهٔ شروع به `C01` تغییر می‌کند.
5. تصمیم‌های D-01 تا D-05 به O02 منتقل می‌شوند و Gate آن‌ها حفظ می‌شود.

---

## ۱۰. چک‌لیست تأیید مالک محصول

- [ ] دامنهٔ داخل MVP را خوانده و تأیید کرده‌ام.
- [ ] فهرست خارج از MVP را تأیید کرده‌ام.
- [ ] MVP مستقل تک‌دیتابیس را تأیید کرده‌ام.
- [ ] SaaS، فروش اکانت و Multi-Tenancy را خارج از MVP تأیید کرده‌ام.
- [ ] P0-01 تا P0-05 را بررسی کرده‌ام.
- [ ] PD-01 تا PD-12 را تعیین تکلیف کرده‌ام.
- [ ] D-01 تا D-05 تصمیم یا Gate مشخص دارند.
- [ ] D-06 تا D-09 مالک و وضعیت دارند.
- [ ] معیار پذیرش MVP را تأیید کرده‌ام.
- [ ] پذیرش دستی Chrome/Firefox و چاپگر را تأیید کرده‌ام.
- [ ] می‌دانم تا این تأیید، C01 و کدنویسی شروع نمی‌شود.

---

## ۱۱. امضای تأیید

| فیلد | مقدار |
|---|---|
| نام تأییدکننده | — |
| نقش | مالک محصول |
| تاریخ تأیید | — |
| نسخهٔ سند | پیش‌نویس ۰.۱ |
| تصمیم | تأیید / تأیید مشروط / رد |
| ملاحظات | — |

> تا تکمیل این جدول، وضعیت سند **پیش‌نویس** و وضعیت P0-06 **باز** است. این سند به‌تنهایی مجوز شروع فاز ۱ نیست.
