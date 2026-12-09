# Coding، Account Pack و ماتریس ثبت MVP پایهٔ حسابداری

تسک: `P0-02` (با اصلاحات ممیزی در `P0-03` و اصلاحیهٔ چندشعبه‌ای `P0-06`)
تاریخ: ۲۰۲۶-۱۱-۲۸ — بازبینی ۲۰۲۶-۱۲-۰۱
وضعیت: طراحی نهایی؛ اجرایی‌نشده
وابستگی: `P0-01`
قرارداد حاکم بر تصمیم‌های جدید: `.codex/MVP-MULTIBRANCH-VALUATION-VOID-AMENDMENT.md`
مرجع Dimension و Party Role: `.codex/MVP-DIMENSION-PARTY-ROLE-AND-SETTLEMENT-CONTRACTS.md`

این سند مرجع Coding، نمودار حساب پایه، mapping منطقی و ثبت تمام عملیات مالی MVP است. این سند مجوز تغییر کد یا اجرای migration نیست؛ قرارداد طراحی برای فاز ۱ و مهاجرت `P0-05` است.

---

## ۱. دامنه و تصمیم‌های نهایی

1. Coding سه‌سطحی ثابت `Group/Class/Subsidiary` است؛ کد چهاررقمی فعلی همان Subsidiary می‌ماند و هیچ حساب تاریخی renumber نمی‌شود. سطح چهارم «تفصیلی» شناور و بدون کد حسابی است.
2. Account Pack پایه `BASE_IR@2.0.0` شامل ۵۱ حساب (۵ Group، ۹ Class، ۳۷ Subsidiary) و ۳۸ کلید mapping است.
3. Serviceها هرگز کد عددی حساب را hard-code نمی‌کنند؛ resolver فقط از mapping فعال همان Store استفاده می‌کند.
4. GL همیشه در ارز پایه و متوازن ثبت می‌شود؛ مبلغ اصلی، نرخ و مبلغ پایه snapshot می‌شوند.
5. Party، Cost Center، Profit Center، Project، Treasury Account و Warehouse از موتور Dimension استفاده می‌کنند؛ Store/Branch/Fiscal Year/Period ساختار native باقی می‌مانند.
6. Receipt/Payment، Advance، Allocation، Netting، Transfer، Expense، Other Income و Capital همه از قرارداد مشترک Treasury Document استفاده می‌کنند.
7. Allocation و Netting گردش وجه ایجاد نمی‌کنند؛ Transfer دقیقاً یک JE و دو Treasury leg دارد.
8. Opening جدید یک Batch و یک JE دارد؛ Opening تاریخی بدون بازنویسی GL به مدل جدید backfill می‌شود.
9. اصلاح سند Posted فقط با reversal متصل و اثر عملیاتی معکوس انجام می‌شود؛ reversal عمومی فقط GL برای اسناد دارای اثر انبار/تخصیص کافی نیست.
10. روش پیش‌فرض ارزش‌گذاری در سطح شعبه و یک‌بار انتخاب می‌شود: میانگین موزون متحرک یا FIFO. شناسایی ویژه برای کالای دارای لات/سریال و در سطح لات است. تغییر روش پس از اولین حرکت Posted فقط ابتدای سال مالی جدید با موجودی صفر و تأیید مالی مجاز است.
11. پیش‌فروش با پیش‌نویس و رزرو انجام می‌شود؛ تا قطعی‌شدن فروش هیچ GL یا COGS ثبت نمی‌شود.
12. انتقال مستقیم بین شعب با حساب «کالای در راه» و تأیید شعبهٔ مقصد انجام می‌شود.
13. سند دستی فقط GL و فقط روی حساب‌های غیرکنترلی است؛ حساب انبار، طرف‌حساب، خزانه و مالیات در سند دستی ممنوع است.
14. مهاجرت با `Expand → Backfill → Dual-write → Switch → Contract` و parity gate انجام می‌شود.

خارج از دامنه این سند: Print Agent، صندوق سیستم‌عامل، طراح فاکتور/سربرگ، موتور فاکتور سفارشی، ماژول دارایی ثابت، حقوق و دستمزد، تولید، ارز پیشرفته و revaluation.

---

## ۲. مبنای فعلی و شکاف‌هایی که باید بسته شوند

مبنای کد در `main`:

- ۳۱ حساب: ۵ Group و ۲۶ Subsidiary.
- کد string چهاررقمی با پیشوند ماهیت `1..5`.
- فقط `1103` و `2101` اکنون `requires_party=true` دارند.
- ۱۸ کلید mapping در `config/accounting.php` وجود دارد؛ `account_packs` و `account_mappings` فیزیکی نیستند.
- Treasury Account نوع Card فعلاً به GL بانک `1102` متصل است.
- Receipt/Payment فعلی فقط با allocation به فاکتور ثبت می‌شوند.
- Opening GL و Opening Inventory دو JE مستقل می‌سازند.
- reversal عمومی فقط GL را معکوس می‌کند.
- Cash Flow فعلی به کدهای ثابت `1101` و `1102` وابسته است.
- یکتایی JE بر اساس `(source_type, source_id, entry_kind, branch_id)` است و برای چند رویداد مستقل روی یک منبع، مانند تسویه و برگشت چک، کافی نیست.

شمار «۲۶ حسابی» در پژوهش قدیمی، تعداد Subsidiaryها بوده و با Seeder/test فعلی تطبیق ندارد.

---

## ۳. Coding نهایی

### ۳.۱ قالب و ساختار

کد حساب دقیقاً چهار رقم string است و سه سطح ثابت دارد:

```text
Level 1 — Group:       N000    مثال: 1000 دارایی‌ها
Level 2 — Class:       NG00    مثال: 1100 دارایی جاری
Level 3 — Subsidiary:  NGSS    مثال: 1101 صندوق
Level 4 — تفصیلی:      بدون کد حسابی؛ Dimension
```

- `N`: ماهیت حساب، یکی از `1..5`.
- `G`: بلوک عملکردی، برای حساب‌های فعال MVP از `1..8`.
- `SS`: شمارهٔ ترتیبی داخل بلوک، از `01..99`.
- `NG00` یک **Class واقعی** و non-postable است؛ عنوان رزرو نیست.
- `NGSS` تنها سطح قابل ثبت در GL است.
- تفصیلی (مشتری، تأمین‌کننده، انبار، صندوق/بانک، پروژه، مرکز هزینه) کد حسابی نمی‌گیرد و از `dimension_values` استفاده می‌کند.

Regex:

```text
Group:       ^[1-5]000$
Class:       ^[1-5][1-8]00$
Subsidiary:  ^[1-5][1-8](?:0[1-9]|[1-9][0-9])$
```

بلوک `9` یعنی `N900..N999` و در MVP غیرفعال است. حساب انتظامی تا افزودن فیلد صریح `is_memorandum/reporting_class` مجاز نیست.

### ۳.۲ بلوک‌های معتبر

| ماهیت | Group | Classهای فعال | بلوک‌های رزرو |
|---|---|---|---|
| دارایی | `1000` | `1100` جاری؛ `1200` غیرجاری | `13xx..18xx` توسعه؛ `19xx` انتظامی غیرفعال |
| بدهی | `2000` | `2100` جاری؛ `2200` بلندمدت (رزرو) | `23xx..28xx` توسعه؛ `29xx` انتظامی غیرفعال |
| سرمایه | `3000` | `3100` سرمایه/سود انباشته؛ `3200` برداشت و contra | `33xx..38xx` توسعه؛ `39xx` انتظامی غیرفعال |
| درآمد | `4000` | `4100` عملیاتی و contra؛ `4200` سایر درآمد | `43xx..48xx` توسعه؛ `49xx` انتظامی غیرفعال |
| هزینه | `5000` | `5100` بهای تمام‌شده و عملیاتی؛ `5200` مالی/بانکی | `53xx..58xx` توسعه؛ `59xx` انتظامی غیرفعال |

Classهای ساخته‌شده در MVP: `1100`, `1200`, `2100`, `3100`, `3200`, `4100`, `4200`, `5100`, `5200`. کل `2200` فقط رزرو است و در MVP حساب فرزند ندارد. همهٔ ۳۱ کد فعلی با این قرارداد سازگار هستند.

### ۳.۳ قواعد ساختار و immutability

1. posting فقط روی Subsidiary فعال و leaf انجام می‌شود.
2. Group، Class و حساب `opening_only` در JE معمولی پذیرفته نمی‌شوند.
3. زنجیرهٔ والد: `Subsidiary → Class → Group`. معین هم‌Store و هم‌نوع با Class است.
4. `code`, `level`, `type`, `parent_id`, `normal_balance`, `is_contra` و `posting_policy` پس از اولین ردیف GL یا داشتن فرزند قابل تغییر نیستند.
5. `store_id` حساب هرگز تغییر نمی‌کند.
6. `requires_party` تاریخی به `account_dimension_requirements` نسخه‌دار منتقل می‌شود؛ تغییر نیاز Dimension روی حساب استفاده‌شده، posting قبلی را بازنویسی نمی‌کند.
7. نام، توضیح و غیرفعال‌سازی با Audit مجاز است؛ غیرفعال‌سازی فقط posting جدید را می‌بندد و reversal تاریخی را متوقف نمی‌کند.
8. حذف حساب دارای فرزند، GL، mapping فعال یا Dimension Value متصل مجاز نیست.
9. `normal_balance` پیش‌فرض حساب است، نه ممنوعیت ردیف معکوس؛ contraها با `is_contra` و ماهیت معکوس مشخص می‌شوند، نه فهرست ثابت کد.
10. قفل‌های وابسته به تاریخچه در Model/Service و Transaction کنترل می‌شوند؛ regex/prefix/نوع در سطح DB و مدل نیز قابل اعتبارسنجی‌اند.
11. معینی که بعداً فرزند می‌گیرد از posting جدید خارج می‌شود؛ گردش تاریخی‌اش حفظ و در گزارش با فرزندان تجمیع می‌شود.
12. ارتقای `BASE_IR@1.0.0` به `@2.0.0` فقط additive است: ۹ Class و حساب `1109` اضافه و `parent_id` معین‌ها اصلاح می‌شود؛ کد، نام و تنظیمات کاربر overwrite نمی‌شود.

---

## ۴. Account Pack پایه

### ۴.۱ حساب‌های هدف

`BASE_IR@2.0.0` مجموعاً ۵۱ حساب دارد: ۵ Group، ۹ Class و ۳۷ Subsidiary. حساب‌های `جدید` به‌صورت additive ایجاد می‌شوند و کد موجود تغییر نمی‌کند.

| Code | نام | نوع | Level | مانده | Party | سیاست |
|---|---|---|---|---|---|---|
| `1000` | دارایی‌ها | asset | Group | debit | — | non-postable |
| `1100` | دارایی جاری | asset | Class | debit | — | non-postable |
| `1101` | صندوق | asset | Subsidiary | debit | — | postable |
| `1102` | بانک | asset | Subsidiary | debit | — | postable |
| `1103` | حساب‌های دریافتنی | asset | Subsidiary | debit | بله | postable |
| `1104` | موجودی کالا | asset | Subsidiary | debit | — | postable |
| `1105` | پیش‌پرداخت‌های عمومی | asset | Subsidiary | debit | — | postable |
| `1106` | مالیات بر ارزش افزوده قابل بازیافت | asset | Subsidiary | debit | — | postable |
| `1107` | چک‌های دریافتنی | asset | Subsidiary | debit | — | postable |
| `1108` جدید | پیش‌پرداخت تأمین‌کننده‌ها | asset | Subsidiary | debit | بله | postable |
| `1109` جدید | کالای در راه بین شعب | asset | Subsidiary | debit | — | postable |
| `1200` | دارایی غیرجاری | asset | Class | debit | — | non-postable |
| `1201` | دارایی‌های ثابت | asset | Subsidiary | debit | — | postable |
| `2000` | بدهی‌ها | liability | Group | credit | — | non-postable |
| `2100` | بدهی جاری | liability | Class | credit | — | non-postable |
| `2101` | حساب‌های پرداختنی | liability | Subsidiary | credit | بله | postable |
| `2102` | مالیات بر ارزش افزوده پرداختنی | liability | Subsidiary | credit | — | postable |
| `2103` | چک‌های پرداختنی | liability | Subsidiary | credit | — | postable |
| `2104` | هزینه‌های تعهدی | liability | Subsidiary | credit | — | postable |
| `2105` جدید | پیش‌دریافت‌های مشتریان | liability | Subsidiary | credit | بله | postable |
| `3000` | سرمایه | equity | Group | credit | — | non-postable |
| `3100` | سرمایه و سود انباشته | equity | Class | credit | — | non-postable |
| `3101` | سرمایه مالک | equity | Subsidiary | credit | — | postable |
| `3102` | سود و زیان انباشته | equity | Subsidiary | credit | — | postable |
| `3103` جدید | حساب متوازن‌کننده افتتاحیه | equity | Subsidiary | credit | — | opening_only |
| `3200` | برداشت و contra equity | equity | Class | debit | — | non-postable |
| `3201` جدید | برداشت سرمایه | equity | Subsidiary | debit | — | postable، contra |
| `4000` | درآمدها | revenue | Group | credit | — | non-postable |
| `4100` | درآمد عملیاتی | revenue | Class | credit | — | non-postable |
| `4101` | فروش کالا | revenue | Subsidiary | credit | — | postable |
| `4102` | برگشت از فروش | revenue | Subsidiary | debit | — | postable، contra |
| `4103` | تخفیفات فروش | revenue | Subsidiary | debit | — | postable، contra |
| `4104` | درآمد تعدیل موجودی | revenue | Subsidiary | credit | — | postable |
| `4200` | سایر درآمدها | revenue | Class | credit | — | non-postable |
| `4201` جدید | سایر درآمدها | revenue | Subsidiary | credit | — | postable |
| `4202` جدید | درآمد بهره | revenue | Subsidiary | credit | — | postable |
| `4203` جدید | سود تسعیر تسویه | revenue | Subsidiary | credit | — | postable |
| `5000` | هزینه‌ها | expense | Group | debit | — | non-postable |
| `5100` | بهای تمام‌شده و هزینهٔ عملیاتی | expense | Class | debit | — | non-postable |
| `5101` | بهای تمام‌شده کالای فروش‌رفته | expense | Subsidiary | debit | — | postable |
| `5102` | هزینه اجاره | expense | Subsidiary | debit | — | postable |
| `5103` | هزینه حقوق و دستمزد | expense | Subsidiary | debit | — | postable |
| `5104` | هزینه آب، برق و گاز | expense | Subsidiary | debit | — | postable |
| `5105` | سایر هزینه‌های عملیاتی | expense | Subsidiary | debit | — | postable |
| `5106` | اختلاف قیمت برگشت خرید | expense | Subsidiary | debit | — | postable |
| `5107` | کسری و اختلاف موجودی | expense | Subsidiary | debit | — | postable |
| `5108` | هزینه خدمات و کالای غیرانباری | expense | Subsidiary | debit | — | postable |
| `5200` | هزینه‌های مالی و بانکی | expense | Class | debit | — | non-postable |
| `5201` جدید | هزینه‌های بانکی و مالی | expense | Subsidiary | debit | — | postable |
| `5202` جدید | اختلاف گرد کردن ارز | expense | Subsidiary | debit | — | postable |
| `5203` جدید | زیان تسعیر تسویه | expense | Subsidiary | debit | — | postable |

نکات:

- `1109` فقط برای انتقال بین شعب استفاده می‌شود و در انتقال داخل یک شعبه گردش ندارد.
- `1105` برای prepaid عمومی می‌ماند و با `1108` پیش‌پرداخت تأمین‌کننده اشتباه نمی‌شود.
- وجود `1201` یا `5103` ماژول دارایی ثابت یا حقوق و دستمزد را فعال نمی‌کند؛ این حساب‌ها برای Opening، mapping و گزارش پایه هستند.
- `3103` فقط در Opening/Migration مجاز است و جایگزین انتخاب خودکار `retained_earnings` برای افتتاح نیست.
- `5202` فقط گرد کردن تبدیل ارز است؛ سود/زیان واقعی تسویه در `4203/5203` ثبت می‌شود.
- سود/زیان تسعیر بازار بازیابی‌شده خارج از MVP است، اما اختلاف نرخ تحقق‌یافته هنگام دریافت/پرداخت، تخصیص و تهاتر جزو قرارداد MVP است.
- `income_summary` در Pack پایه وجود ندارد؛ Closing مستقیم به `3102` منتقل می‌شود.
- `purchase_discounts` حساب جدا ندارد؛ سیاست پایه، تخفیف خرید را خالص در بهای خرید می‌گنجاند.

### ۴.۲ تفکیک Packها

| Pack | مسئولیت | حساب‌های contributeشده |
|---|---|---|
| `core.accounting@1.0.0` | اسکلت، Classها، سرمایه، درآمد/هزینه عمومی و ارز | `1000`, `2000`, `3000`, `4000`, `5000`؛ `1100`, `1200`, `2100`, `3100`, `3200`, `4100`, `4200`, `5100`, `5200`؛ `1105`, `1201`, `2104`؛ `3101..3103`, `3201`؛ `4201..4203`؛ `5102..5105`, `5202`, `5203` |
| `trade@1.0.0` | فروش/خرید/انبار، انتقال بین شعب و بازگشت | `1103`, `1104`, `1109`, `2101`؛ `4101..4104`؛ `5101`, `5106..5108` |
| `treasury@1.0.0` | نقد، بانک، چک، Advance و هزینه بانکی | `1101`, `1102`, `1107`, `1108`, `2103`, `2105`, `5201` |
| `tax.vat@1.0.0` | VAT خرید و فروش | `1106`, `2102` |
| `opening@1.0.0` | سیاست و mapping افتتاح | حساب جدید ندارد؛ `opening_balance_equity` را به `3103` متصل می‌کند |

مجموع Packهای حساب‌دار ۵۱ حساب است: ۵ Group، ۹ Class و ۳۷ Subsidiary. Pack صنفی آینده فقط حساب/کلید namespace‌دار خود را اضافه می‌کند و نباید حساب یا mapping پایه را overwrite کند.

### ۴.۳ قرارداد فیزیکی Account Pack

جداول هدف:

```text
account_packs
- id, code, version, name, is_system, is_active, manifest_hash

account_pack_items
- id, account_pack_id, item_key, code, name, type, level, parent_code
- normal_balance, requires_party, is_contra, posting_policy
- subledger_kind: none | party | inventory | treasury | tax
- is_optional, sort_order
- unique(account_pack_id, item_key)
- unique(account_pack_id, code)

store_account_packs
- store_id, account_pack_id, applied_at, applied_by, is_active
- unique(store_id, account_pack_id)

account_mappings
- id, store_id, account_pack_id, mapping_key, account_id
- is_active, effective_from, created_by, version
- unique(store_id, mapping_key)
```

`account_mappings` در ERD اولیه `(store_id, account_pack_id, mapping_key)` یکتا داشت؛ در P0-02 به `(store_id, mapping_key)` تغییر می‌کند تا دو Pack فعال نتوانند کلید یکسان با اولویت ضمنی داشته باشند. `account_pack_id` فقط منبع contribution را ثبت می‌کند.

قواعد apply:

1. Pack نسخه‌دار و immutable است؛ ارتقا با Pack version جدید انجام می‌شود.
2. apply ابتدا dry-run دارد و تداخل `(store_id, code)` یا `(store_id, mapping_key)` را متوقف می‌کند.
3. حساب Missing فقط ایجاد می‌شود؛ نام، parent، فعال‌بودن یا customization کاربر بازنویسی نمی‌شود.
4. mapping مقصد باید Subsidiary فعال، هم‌Store و سازگار با نوع/سیاست Pack باشد.
5. mapping نبودن یا نامعتبربودن خطای صریح posting است؛ fallback به اولین حساب یا پیشوند مشابه مجاز نیست.
6. تغییر mapping با Audit و version ثبت می‌شود و JE تاریخی بازنویسی نمی‌شود.
7. هر JE Line، `mapping_key_snapshot`, `account_pack_version_snapshot` و `account_id` ثبت‌شده را نگه می‌دارد.
8. حذف/غیرفعال‌سازی Pack حساب دارای گردش یا داده تاریخی را حذف نمی‌کند.

---

## ۵. mapping keys پایه

هر ۳۷ حساب Subsidiary یک mapping دارد؛ `card` یک alias سازگاری برای `bank` است و در مجموع ۳۸ کلید ایجاد می‌کند.

| دامنه | mapping_key | حساب پیش‌فرض | ملاحظه |
|---|---|---:|---|
| Treasury | `cash` | `1101` | fallback ایجاد TreasuryAccount؛ posting واقعی اولویت با TreasuryAccount دارد |
| Treasury | `bank` | `1102` | fallback ایجاد TreasuryAccount |
| Treasury | `card` | `1102` | سازگاری؛ Card فعلی مانند بانک گزارش می‌شود |
| Treasury | `checks_receivable` | `1107` | تا وصول، non-cash |
| Treasury | `checks_payable` | `2103` | تا خرج، non-cash |
| Trade | `accounts_receivable` | `1103` | Party اجباری |
| Trade | `accounts_payable` | `2101` | Party اجباری |
| Trade | `inventory` | `1104` | Warehouse اجباری |
| Trade | `goods_in_transit` | `1109` | فقط انتقال بین شعب؛ Dimension شعبهٔ مبدأ |
| Trade | `cogs` | `5101` | Warehouse اجباری |
| Trade | `sales` | `4101` | درآمد خالص مالیات |
| Trade | `sales_returns` | `4102` | برگشت درآمد |
| Trade | `sales_discounts` | `4103` | فقط در سیاست تخفیف جدا؛ در سیاست پایه استفاده نمی‌شود |
| Trade | `services_expense` | `5108` | خرید/برگشت کالای غیرانباری |
| Trade | `purchase_return_difference` | `5106` | میتواند بدهکار یا بستانکار شود |
| Inventory | `inventory_adjustment_gain` | `4104` | مازاد شمارش |
| Inventory | `inventory_adjustment_loss` | `5107` | کسری/ابطال سریال |
| Tax | `vat_receivable` | `1106` | compatibility/default مالیات خرید |
| Tax | `vat_payable` | `2102` | compatibility/default مالیات فروش |
| Advance | `customer_advances` | `2105` | بدهی و Party مشتری |
| Advance | `supplier_advances` | `1108` | دارایی و Party تأمین‌کننده |
| Equity | `capital` | `3101` | آورده سرمایه |
| Equity | `drawings` | `3201` | برداشت سرمایه، contra equity |
| Equity | `retained_earnings` | `3102` | Closing و انتقال سود/زیان |
| Opening | `opening_balance_equity` | `3103` | فقط Opening/Migration |
| General | `prepaid_expenses` | `1105` | پیش‌پرداخت عمومی، نه Advance تأمین‌کننده |
| General | `fixed_assets` | `1201` | Opening/سرمایه غیرنقدی |
| General | `accrued_expenses` | `2104` | Opening/commitment |
| General | `other_income` | `4201` | سایر درآمد |
| General | `interest_income` | `4202` | بهره/درآمد بانکی |
| Currency | `realized_fx_gain` | `4203` | سود واقعی تسویه/تخصیص/تهاتر |
| General | `misc_expense` | `5105` | fallback هزینه عمومی، نه suspense |
| General | `rent_expense` | `5102` | هزینه اجاره |
| General | `payroll_expense` | `5103` | expense پایه؛ ماژول حقوق فعال نمی‌شود |
| General | `utilities_expense` | `5104` | آب/برق/گاز |
| Treasury | `bank_fees_expense` | `5201` | کارمزد و هزینه بانکی |
| Currency | `currency_rounding_difference` | `5202` | فقط گرد کردن تبدیل ارز |
| Currency | `realized_fx_loss` | `5203` | زیان واقعی تسویه/تخصیص/تهاتر |

قواعد resolver:

- ترتیب انتخاب: `TreasuryAccount.gl_account_id` برای وجه واقعی، سپس Tax Mapping برای مالیات، سپس Account Mapping برای سایر حساب‌ها.
- `cash` و `bank` نباید جای GL انتخاب‌شدهٔ TreasuryAccount را بگیرند.
- `vat_receivable/vat_payable` برای سازگاری می‌مانند؛ منبع حقیقت مالیات `tax_account_mappings` است.
- `capital_contribution`, `capital_withdrawal`, `purchase` و `purchase_returns` alias موازی ایجاد نمی‌شوند؛ عملیات از `capital/drawings` و حساب‌های خرید استفاده می‌کنند.
- mapping key صنفی جدید namespace دارد، مانند `industry.apparel.sales`؛ کلید پایه بدون migration رسمی قابل بازتعریف نیست.

---

## ۶. تصمیمات ارز و Dimension

### ۶.۱ ارز

#### ثبات ارز پایه و دقت

- هر Store یک `base_currency_id` دارد؛ برای دادهٔ فعلی `IRR` با نرخ ۱ backfill می‌شود.
- تغییر ارز پایه قبل از اولین Posted JE یا Opening، فقط با Audit و بررسی نرخ ۱ مجاز است.
- پس از اولین Posted JE، ارز پایه قفل می‌شود؛ تغییر آن در MVP مجاز نیست و نیازمند مهاجرت رسمی یا Store/database جدید است، چون GL تاریخی به ارز پایهٔ قبلی ثبت شده است.
- مبلغ اصلی: `decimal(24,4)`؛ مبلغ پایه و `debit/credit`: `decimal(24,2)`؛ نرخ: `decimal(28,8)`؛ MVP فقط precision بین ۰ تا ۴ را پشتیبانی می‌کند.
- گرد کردن مبلغ اصلی به `currencies.precision` و مبلغ پایه به دو رقم اعشار، با نصف‌به‌بالا انجام می‌شود؛ float در محاسبات مالی استفاده نمی‌شود.
- نرخ به شکل `base_per_quote` تعریف می‌شود: `base_amount = original_amount × exchange_rate_snapshot`.
- اسناد تجاری و Treasury: `currency_id`, `exchange_rate_snapshot`, `original_amount`, `base_amount`.
- JE Line: `currency_id`, `exchange_rate_snapshot`, `original_debit`, `original_credit`؛ `debit/credit` موجود مبلغ ارز پایه است.
- تراز فقط بر اساس `debit/credit` پایه کنترل می‌شود؛ جمع مبلغ‌های اصلی چندارزی لزوماً متوازن نیست.
- نرخ در تاریخ سند انتخاب و با `rate_source_snapshot`, `rate_effective_at_snapshot` و `currency_rate_id nullable` ثبت می‌شود؛ نرخ امروز برای سند تاریخی استفاده نمی‌شود.
- TreasuryAccount در MVP یک `currency_id` دارد و Receipt/Payment باید هم‌ارز آن باشد؛ Check و ReturnRefund نیز ارز و نرخ snapshot دارند.
- Invoice fields موجود به‌عنوان base حفظ می‌شوند و fields اصلی مانند `original_total/original_tax_total` و line equivalents اضافه می‌شوند.
- `IRT` در backfill خودکار با `IRR` یکی فرض نمی‌شود و نیازمند تأیید صریح است.
- اختلاف ناشی صرفاً از گرد کردن در یک خط مجزا به `currency_rounding_difference` ثبت می‌شود و `non_cash` است.

#### تسویه ارزی واقعی

هر مانده پولی ارزی یک `settlement lot` با مبلغ اصلی، نرخ تاریخی و carrying amount پایه دارد. invoice، Receipt/Payment، Advance و Check مبدأ/مقصد، lot خود را نگه می‌دارند.

قواعد:

1. هنگام recognition، AR/AP/Advance/Check با نرخ تاریخ سند ثبت می‌شود.
2. هنگام تسویه، وجه واقعی با نرخ تاریخ تسویه ثبت می‌شود و مانده مرجع با carrying amount تاریخی بسته می‌شود.
3. اختلاف نرخ واقعی به `realized_fx_gain` یا `realized_fx_loss` می‌رود؛ هرگز به `currency_rounding_difference` منتقل نمی‌شود.
4. تسویه جزئی، carrying amount را متناسب با اصل مبلغ تسویه‌شده کاهش می‌دهد.
5. خط FX در Cash Flow `non_cash` است؛ وجه نقدی/بانکی واقعی دستهٔ همان عملیات را دارد.
6. On-account، Advance Application، Netting و Check Settlement نیز در صورت اختلاف carrying amount، FX واقعی می‌سازند.
7. Netting و Advance Setoff در MVP فقط با ارز اصلی یکسان مجازند؛ تهاتر چندارزی و revaluation مانده‌ها خارج از MVP است.

مثال:

- فاکتور ۱۰۰ دلاری با نرخ ۸۰٬۰۰۰: AR = ۸٬۰۰۰٬۰۰۰.
- دریافت ۱۰۰ دلاری با نرخ ۹۰٬۰۰۰: Dr Bank ۹٬۰۰۰٬۰۰۰ / Cr AR ۸٬۰۰۰٬۰۰۰ / Cr realized_fx_gain ۱٬۰۰۰٬۰۰۰.
- اگر نرخ ۷۰٬۰۰۰ باشد: Dr Bank ۷٬۰۰۰٬۰۰۰ + Dr realized_fx_loss ۱٬۰۰۰٬۰۰۰ / Cr AR ۸٬۰۰۰٬۰۰۰.

### ۶.۲ Dimension

ابعاد اولیه:

```text
party
cost_center
profit_center
project
treasury_account
warehouse
```

قواعد:

- `store_id`, `branch_id`, `fiscal_year_id`, `accounting_period_id` ابعاد تحلیلی نیستند و native باقی می‌مانند.
- AR/AP و Advanceها نیازمند Party هستند؛ Party روی JE Line و Dimension Party dual-write می‌شود.
- Inventory و COGS نیازمند Warehouse هستند؛ Warehouse از Movement مبدأ/مقصد استخراج و snapshot می‌شود.
- هر وجه واقعی Treasury نیازمند Dimension `treasury_account` و Treasury leg متصل به JE Line است.
- Cost Center، Profit Center و Project طبق `account_dimension_requirements` اختیاری/اجباری/پیش‌فرض‌اند.
- Dimension Value باید هم‌Store، فعال و در تاریخ سند معتبر باشد.
- posting روی `value_code_snapshot` و `value_name_snapshot` تاریخی تکیه می‌کند، نه مقدار فعلی Dimension.
- برای تطبیق GL با انبار، pivot `journal_entry_line_inventory_movements` با `journal_entry_line_id`, `inventory_movement_id`, `base_amount` و یکتایی جفت ایجاد می‌شود.
- Dimension Requirement پس از استفاده به‌صورت versionدار تغییر می‌کند؛ requirement جدید روی GL گذشته اعمال retroactive نمی‌شود.

---

## ۷. Tax Mapping و سیاست مالیات

`tax_account_mappings` باید `store_id` نیز داشته باشد و یکتایی آن `(store_id, tax_code_id, effect)` است؛ `account_pack_id` منبع contribution را ثبت می‌کند. چون حساب‌ها Store-scoped هستند، mapping بدون Store یا با دو Pack فعال متناقض معتبر نیست.

| effect | حساب VAT | عملیات |
|---|---|---|
| `sale` | `vat_payable` / `2102` | فروش |
| `sales_return` | `vat_payable` / `2102` | برگشت فروش |
| `purchase` | `vat_receivable` / `1106` | خرید |
| `purchase_return` | `vat_receivable` / `1106` | برگشت خرید |
| `expense` | `vat_receivable` یا mapping صریح | هزینه دارای مالیات قابل بازیافت |
| `other_income` | `vat_payable` یا mapping صریح | سایر درآمد مشمول مالیات |
| `adjustment` | mapping صریح | تعدیل مالیاتی؛ بدون fallback ضمنی |

قواعد:

- نرخ مؤثر در تاریخ سند انتخاب و روی Invoice Tax Line snapshot می‌شود.
- برگشت فروش/خرید از نرخ، قیمت، تخفیف و مالیات snapshot فاکتور اصلی استفاده می‌کند و با نرخ فعلی دوباره محاسبه نمی‌شود.
- تخفیف فروش از مبنای مشمول مالیات کم می‌شود؛ در سیاست پایه درآمد خالص ثبت می‌شود و `sales_discounts` ردیف جدا ندارد.
- هزینه جانبی خرید بر اساس ارزش خالص ردیف‌ها تخصیص می‌یابد؛ برای کالای انباری به Inventory و برای کالای غیرانباری به `services_expense` می‌رود.
- Tax Report از Invoice Tax Line و snapshot ساخته می‌شود و با GL VAT تطبیق داده می‌شود.

---

## ۸. قراردادهای عمومی JE و reversal

### ۸.۱ هویت رویداد

`entry_kind` فقط طبقه‌بندی JE است: `system | manual | opening | closing | reversal`. هویت رویداد باید مستقل باشد:

```text
journal_entries.event_type
unique(store_id, source_type, source_id, event_type, branch_id)
```

نمونه event type:

```text
invoice.post
invoice.return.post
party_adjustment.post
manual.post
receipt.post
payment.post
on_account_application.post
on_account_application.reverse
advance_receipt.post
advance_receipt.reverse
advance_payment.post
advance_payment.reverse
advance_application.post
advance_application.reverse
netting.post
netting.reverse
transfer.post
expense.post
other_income.post
capital_contribution.post
capital_withdrawal.post
check.settle
check.bounce
return_refund.post
pos_session.close
stock_count.post
product_serial.void
opening.post
closing.post
closing.reverse
```

ایندکس فعلی `(source_type, source_id, entry_kind, branch_id)` در Expand حفظ و در کنار event key جدید dual-write می‌شود؛ Contract فقط پس از parity انجام می‌شود.

### ۸.۲ قواعد ثبت

1. تمام JEها از `PostingService` عبور می‌کنند و حداقل دو ردیف متوازن در ارز پایه دارند.
2. JE، سند تجاری، Movement، Allocation و Outbox در یک Transaction ثبت می‌شوند.
3. `idempotency_key` و `request_hash` برای هر عملیات اجباری‌اند؛ تکرار همان request، همان نتیجه را برمی‌گرداند و request متفاوت با کلید یکسان رد می‌شود.
4. Draft هیچ GL، Movement یا Settlement واقعی ندارد.
5. Posted immutable است؛ حذف فیزیکی، ویرایش خطوط و حذف Movement ممنوع است. اصلاح فقط با reversal متصل انجام می‌شود.
6. دوره و سال مالی باید Open باشند؛ ثبت در دوره بسته مجاز نیست.
7. Mapping و Dimension Requirement پیش از posting اعتبارسنجی می‌شوند.
8. مرجوعی فروش/خرید یک سند تجاری مستقل است، نه reversal JE.

### ۸.۳ reversal هدف

- reversal JE به اصل متصل، idempotent و با Dr/Cr معکوس است.
- تاریخ reversal در MVP همان تاریخ اصل JE است و دورهٔ اصل باید Open باشد؛ اگر بسته است، اصلاح فقط با سند تعدیل دوره باز و ارجاع به اصل انجام می‌شود.
- اصل JE همچنان Posted و immutable می‌ماند؛ سند معکوس، اثر خالص را صفر می‌کند.
- برای فروش، خرید، شمارش، Opening، Transfer و Settlement، reversal باید GL و اثر عملیاتی را هم‌زمان معکوس کند.
- برای اسناد انباری، reversal باید حرکت انبار، مصرف/ساخت لایهٔ هزینه و رزرو مرتبط را نیز معکوس کند.
- سند دستی فقط GL است و زیرسیستم ندارد؛ بنابراین reversal آن فقط GL را معکوس می‌کند.
- اگر فاکتور Settlement، Refund یا Allocation فعال دارد، reversal کامل تا برگشت/تسویه آن وابستگی‌ها مجاز نیست.
- reversal نقدی همان `cashflow_category` اصل را با علامت مخالف دارد.
- reversal فقط GL برای سند دارای Movement یا Allocation در هدف ممنوع است.
- یک سند فقط یک reversal فعال دارد؛ ابطال ابطال و double reversal رد می‌شود.
- شمارهٔ سند اصلی و سند معکوس هر دو حفظ و غیرقابل استفادهٔ مجدد می‌شوند.

---

## ۹. ماتریس ثبت فروش، خرید، انبار و Opening

در جدول‌ها `T` یعنی GL حساب TreasuryAccount انتخاب‌شده. مبالغ همه بر حسب ارز پایه‌اند، مگر اینکه خلافش ذکر شود.

### ۹.۱ فروش، خرید و مرجوعی

| رویداد | بدهکار | بستانکار | مبنا | JE / event |
|---|---|---|---|---|
| پیش‌نویس فروش/پیش‌فاکتور | — | — | بدون GL و بدون حرکت انبار | — |
| رزرو موجودی | — | — | فقط `available` را کم می‌کند | `inventory.reserve` |
| پیش‌نویس/سفارش خرید | — | — | بدون GL، بدهی یا موجودی | — |
| پیش‌دریافت قبل از فروش قطعی | `cash`/`bank` = مبلغ دریافتی | `customer_advances` = همان مبلغ | دریافت وجه بدون درآمد | `treasury` / `advance_receipt.post` |
| تأیید فروش عادی یا POS | `accounts_receivable` = کل فاکتور | `sales` = خالص پس از تخفیف و بدون VAT؛ `vat_payable` = VAT | `invoice_total = sales + VAT`؛ تخفیف در sales خالص لحاظ شده | `system` / `invoice.post` |
| COGS فروش، در همان JE | `cogs` = `C` | `inventory` = `C` | `C = Σ total_cost_snapshot` اقلام انباری | `system` / `invoice.post` |
| تأیید خرید | `inventory` = بهای تمام‌شده کالای انباری؛ `services_expense` = کالای غیرانباری؛ `vat_receivable` = VAT | `accounts_payable` = کل فاکتور + هزینه جانبی | هزینه جانبی با وزن ارزش خالص ردیف تخصیص می‌یابد | `system` / `invoice.post` |
| برگشت فروش | `sales_returns` = خالص برگشت؛ `vat_payable` = VAT برگشت؛ `inventory` = `C` | `accounts_receivable` = کل برگشت؛ `cogs` = `C` | قیمت/مالیات/COGS از snapshot فاکتور اصلی | `system` / `invoice.return.post` |
| برگشت خرید | `accounts_payable` = کل برگشت؛ در صورت `D<0`، `purchase_return_difference` = `abs(D)` | `inventory` = `IC`؛ `services_expense` = `SC`؛ `vat_receivable` = `V`؛ در صورت `D>0`، `purchase_return_difference` = `D` | `D = T - IC - SC - V`؛ `IC` با روش ارزش‌گذاری شعبه و بازگشت به لایهٔ اصلی در FIFO/شناسایی ویژه | `system` / `invoice.return.post` |

Dimensionهای اجباری:

- AR/AP: Party.
- Inventory و COGS: Warehouse و اتصال Movement به JE Line.
- درآمد/هزینه: Cost/Profit Center طبق requirement.
- فروش و COGS هم‌زمان در یک JE ثبت می‌شوند؛ COGS سند مستقل نیست.

### ۹.۲ انبار و شمارش

| رویداد | بدهکار | بستانکار | مبنا | JE / event |
|---|---|---|---|---|
| شمارش، مازاد | `inventory` = `G` | `inventory_adjustment_gain` = `G` | `G = movement.total_cost` ورود تعدیل | `system` / `stock_count.post` |
| شمارش، کسری | `inventory_adjustment_loss` = `L` | `inventory` = `L` | `L = movement.total_cost` خروج تعدیل | `system` / `stock_count.post` |
| شمارش مازاد و کسری هم‌زمان | هر دو جفت بالا | هر دو جفت بالا | جمع مازاد و کسری | یک JE / `stock_count.post` |
| رزرو موجودی برای پیش‌فروش | — | — | فقط `available` را برای فروش جدید کم می‌کند؛ Movement و مالکیت فیزیکی ندارد | `inventory.reserve` |
| انتقال بین انبارهای یک شعبه | — | — | بهای خروج مبدأ = بهای ورود مقصد؛ بدون GL | JE ندارد |
| ارسال انتقال بین شعب | `goods_in_transit` = `C` | `inventory` = `C` | `C` بهای دقیق روش شعبهٔ مبدأ؛ Dimension شعبهٔ مبدأ | `system` / `inventory.transfer.dispatch` |
| دریافت انتقال بین شعب | `inventory` = `C` | `goods_in_transit` = `C` | همان `C`؛ Dimension شعبهٔ مبدأ | `system` / `inventory.transfer.receive` |
| ابطال سریال دارای ورود انبار | `inventory_adjustment_loss` = `C` | `inventory` = `C` | هزینه خروج سریال | `system` / `product_serial.void` |

`InventoryService::receive/issue` مستقیم نمی‌تواند GL ایجاد کند؛ هر Movement مالی باید به یک source event و در صورت اثر GL، به JE Line متصل باشد. انتقال داخل یک شعبه فقط مقدار/لایه را جابه‌جا می‌کند و GL ندارد. انتقال بین شعب با `goods_in_transit` و تأیید مقصد انجام می‌شود؛ تحویل جزئی و مغایرت با دلیل و تأیید مالی ثبت می‌شود.

### ۹.۳ Opening و Closing

| رویداد | بدهکار | بستانکار | مبنا | JE / event |
|---|---|---|---|---|
| Opening Batch یکپارچه | دارایی‌های افتتاح: نقد، بانک، AR، موجودی، پیش‌پرداخت، دارایی ثابت | بدهی‌ها: AP، پیش‌دریافت، چک پرداختنی؛ `opening_balance_equity` برای اختلاف | خطوط Balance Sheet متوازن؛ Inventory فقط از اقلام Inventory Opening | `opening` / `opening.post` |
| POS Opening Cash | — | — | فقط شمارش اولیهٔ شیفت | JE ندارد |
| Journal دستی GL-only | حساب‌های معین غیرکنترلی | حساب‌های معین غیرکنترلی | خطوط متوازن؛ حساب کنترلی، Opening/Closing و Group/Class ممنوع | `manual` / `manual.post` |
| Closing | حساب‌های Revenue با مانده خالص بستانکار؛ Expense با مانده خالص بستانکار غیرعادی | حساب‌های Expense با مانده خالص بدهکار؛ Revenue با مانده خالص بدهکار غیرعادی | معکوس ماندهٔ خالص حساب‌های موقت | `closing` / `closing.post` |
| انتقال سود سال | — | `retained_earnings` = `P` | `P = Revenue net - Expense net > 0` | در همان Closing JE |
| انتقال زیان سال | `retained_earnings` = `abs(P)` | — | `P < 0` | در همان Closing JE |
| برگشت Closing | همهٔ بستانکارهای Closing | همهٔ بدهکارهای Closing | JE معکوس متصل | `reversal` / `closing.reverse` |

Opening جدید در سه scope مجاز است:

1. `fiscal_year`: اولین روز نخستین سال مالی Store و قبل از هر Posted Activity.
2. `branch_inception`: `branch.activated_on` و قبل از اولین Posted Activity همان شعبه؛ حتی اگر Store فعالیت تاریخی دارد. مانده‌ها باید شواهد و تأیید مستقل داشته باشند.
3. `warehouse_inception`: `warehouse.activated_on` و قبل از اولین Movement همان انبار؛ فقط خطوط Inventory و با نقل‌قول از انبار مبدأ یا شمارش افتتاحیهٔ تأییدشده.

شعبه و انبار جدید تا ثبت Opening یا اعلام صریح `zero_opening/empty` فعال نمی‌شوند؛ zero opening هیچ JE صفر ندارد. اگر موجودی از انبار دیگری منتقل می‌شود، از Inventory Transfer استفاده می‌شود، نه Opening. سال مالی بعدی با Closing و سند افتتاح خودکار Balance Sheet شروع می‌شود و Opening دستی ندارد. Manual Opening و Inventory Opening جدید credit جداگانه Retained Earnings نمی‌سازند.

### ۹.۴ ارزش‌گذاری و لایه‌های هزینه

`branches.valuation_method` روش پیش‌فرض شعبه را تعیین می‌کند: `moving_average | fifo`. شناسایی ویژه یک override کالا است (`products.valuation_method_override`) و فقط برای کالای دارای `track_batches` یا `track_serials` مجاز است. استخر هزینه `(warehouse_id, product_id)` است.

| رویداد | میانگین موزون | FIFO | شناسایی ویژه (لات) |
|---|---|---|---|
| ورود خرید/تعدیل مازاد | ارزش و مقدار جمع می‌شود؛ میانگین بازمحاسبه | لایهٔ جدید با بهای همان ورود | لات جدید با بهای همان ورود |
| خروج فروش/تعدیل کسری | میانگین لحظهٔ خروج | مصرف از قدیمی‌ترین لایه دارای مانده | انتخاب صریح لات از لات‌های موجود |
| برگشت خرید | کاهش ارزش به بهای برگشت | بازگشت به لایهٔ اصلی؛ در نبود آن لایهٔ معکوس ارجاع‌دار | بازگشت همان لات |
| برگشت فروش | افزودن به ارزش با بهای COGS اصلی | بازگشت به لایهٔ اصلی مصرف‌شده | بازگشت همان لات |
| ابطال حرکت | معکوس محاسبهٔ اصل | بازگرداندن مصرف لایه | بازگرداندن همان لات |
| انتقال بین شعب | حمل بهای دقیق | حمل لایه‌های مصرف‌شده | حفظ هویت لات و بهای آن |

قواعد:

1. `inventory_cost_layers` برای شعبه‌های FIFO و برای کالاهای شناسایی ویژه فعال است؛ برای میانگین، `average_cost` و `inventory_value` منبع حقیقت‌اند.
2. `inventory_movement_cost_allocations` مصرف لایه/لات را برای هر Movement ثبت می‌کند و برای بازگشت/ابطال قابل ردیابی است.
3. بهای واحد و مبلغ در سند نهایی snapshot می‌شوند؛ بازمحاسبهٔ گذشته ممنوع است.
4. `sum(layer.quantity_remaining × layer.unit_cost) = inventory_value` و `sum(movement cost allocations) = COGS + adjustment` باید برقرار باشد.
5. هیچ روشی موجودی منفی تولید نمی‌کند؛ کمبود با رزرو/تأمین مدیریت می‌شود. تأیید فروش بر اساس موجودی فیزیکی انبار است، نه وضعیت پیش‌نویس تأمین.
6. تغییر روش پیش‌فرض بعد از اولین Movement Posted ممنوع است؛ تنها استثنا ابتدای سال مالی جدید با موجودی صفر، نبود رزرو/کالای در راه و تأیید مالی است (D-12).
7. کد لات خودکار ساخته می‌شود: `LOT-{branch_code}-{yyyyMMdd}-{sequence}`؛ کاربر کد لات وارد نمی‌کند.
8. تنظیم کالا همان `track_batches` و `track_serials` موجود است؛ بهای لات از ردیف خرید/رسید گرفته می‌شود و لات master دستی لازم نیست.

### ۹.۵ سند دستی — فقط GL

سند دستی در MVP فقط روی حساب‌های غیرکنترلی ثبت می‌شود. حساب کنترلی با `subledger_kind != none` رد می‌شود.

| `subledger_kind` | حساب نمونه | سند دستی | مسیر مجاز |
|---|---|---|---|
| `none` | هزینه، درآمد، سرمایه | مجاز | خود سند دستی |
| `party` | `1103`, `2101`, `2105`, `1108` | ممنوع | برگشت/Refund/on-account/Advance/Netting یا سند تعدیل طرف‌حساب |
| `inventory` | `1104`, `1109` | ممنوع | شمارش/تعدیل انبار، Opening، انتقال |
| `treasury` | `1101`, `1102` | ممنوع | Receipt/Payment، Expense، Other Income، Transfer |
| `tax` | `1106`, `2102` | ممنوع | فاکتور خرید/فروش، برگشت، گزارش مالیات |

قواعد:

1. سند دستی فقط روی معین فعال، leaf و non-`opening_only` ثبت می‌شود؛ Group/Class پذیرفته نمی‌شود.
2. انتخاب حساب کنترلی خطای صریح می‌دهد و کاربر را به سند تخصصی همان دامنه راهنمایی می‌کند.
3. تنها مجوز `accounting.manual_journal.gl` است؛ مجوز `controlled` یا payload زیرسیستم وجود ندارد.
4. سند دستی نمی‌تواند Movement، Open Item، Treasury Leg، رزرو، تخصیص یا Opening بسازد.
5. ابطال سند دستی فقط GL را معکوس می‌کند.
6. ردیف دستی AR/AP موجود بدون Open Item یک parity blocker است (D-11) و باید backfill یا quarantine شود.
7. اگر تعدیل طرف‌حسابی با اسناد موجود پوشش داده نشود، از سند «تعدیل طرف‌حساب» استفاده می‌شود.

### ۹.۶ سند تعدیل طرف‌حساب

سند کوچک و مستقل برای اصلاح ماندهٔ AR/AP در سطح Party؛ جایگزین سند دستی روی حساب کنترلی است.

| اثر | بدهکار | بستانکار | مبنا |
|---|---|---|---|
| `increase_receivable` | `accounts_receivable` | `gl_account_id` | افزایش طلب مشتری |
| `decrease_receivable` | `gl_account_id` | `accounts_receivable` | کاهش/حذف طلب مشتری |
| `increase_payable` | `gl_account_id` | `accounts_payable` | افزایش بدهی به تأمین‌کننده |
| `decrease_payable` | `accounts_payable` | `gl_account_id` | کاهش/حذف بدهی به تأمین‌کننده |

قواعد:

1. `gl_account_id` باید معین فعال، leaf و غیرکنترلی (`subledger_kind=none`) باشد.
2. سند فقط یک Party و یک مبلغ دارد؛ Allocation نیست و فاکتور/outstanding را تغییر نمی‌دهد.
3. Open Item Adjustment با `source_type=party_adjustment` در همان Transaction ثبت می‌شود.
4. اگر ماندهٔ AR/AP همان شعبه منفی شود، سند رد می‌شود؛ برای ماندهٔ بستانکار از on-account/Advance استفاده شود.
5. مجوزهای `accounting.party_adjustment.create` و `accounting.party_adjustment.post` جدا هستند.
6. ابطال با reversal متصل، GL و Open Item Adjustment را با هم معکوس می‌کند.
7. ارز پایه و دلیل اجباری؛ تعدیل ارزی خارج از MVP است.
8. برای اصلاح یک فاکتور خاص، ابتدا برگشت/Refund استفاده می‌شود.

---

## ۱۰. ماتریس ثبت خزانه و تسویه

### ۱۰.۱ Receipt، Payment و Advance

| رویداد | بدهکار | بستانکار | Treasury leg / cashflow | event |
|---|---|---|---|---|
| Receipt نقدی/بانکی/کارت، مستقیم یا on-account | `T` | `accounts_receivable` | یک leg واقعی / `operating` | `receipt.post` |
| Payment نقدی/بانکی/کارت، مستقیم یا on-account | `accounts_payable` | `T` | یک leg واقعی / `operating` | `payment.post` |
| Receipt چکی برای فاکتور | `checks_receivable` | `accounts_receivable` | بدون TreasuryAccount / `non_cash` | `receipt.post` |
| Payment چکی برای فاکتور | `accounts_payable` | `checks_payable` | بدون TreasuryAccount / `non_cash` | `payment.post` |
| Advance Receipt مشتری، نقدی | `T` | `customer_advances` | یک leg واقعی / `operating` | `advance_receipt.post` |
| Advance Receipt مشتری، چکی | `checks_receivable` | `customer_advances` | بدون TreasuryAccount / `non_cash` | `advance_receipt.post` |
| Advance Payment تأمین‌کننده، نقدی | `supplier_advances` | `T` | یک leg واقعی / `operating` | `advance_payment.post` |
| Advance Payment تأمین‌کننده، چکی | `supplier_advances` | `checks_payable` | بدون TreasuryAccount / `non_cash` | `advance_payment.post` |
| Direct Allocation هنگام Receipt/Payment | — | — | فقط Treasury Allocation؛ JE اضافه ندارد | بخشی از Receipt/Payment |
| On-account بدون Advance | مثل Receipt/Payment عادی | مثل Receipt/Payment عادی | AR/AP عمومی Party | `receipt.post` یا `payment.post` |

`on_account` یعنی دریافت/پرداخت روی AR/AP بدون فاکتور؛ با Advance تفاوت دارد. Party روی AR/AP و Advance اجباری است.

### ۱۰.۲ تخصیص بعدی و تهاتر

| رویداد | بدهکار | بستانکار | Treasury leg | event |
|---|---|---|---|---|
| Advance Application مشتری به فاکتور فروش | `customer_advances` به carrying amount مبدأ | `accounts_receivable` به carrying amount مقصد | ندارد / `non_cash` | `advance_application.post` |
| Advance Application تأمین‌کننده به فاکتور خرید | `accounts_payable` به carrying amount مقصد | `supplier_advances` به carrying amount مبدأ | ندارد / `non_cash` | `advance_application.post` |
| On-account Application دریافت مشتری به فاکتور | `accounts_receivable` به carrying amount سند on-account | `accounts_receivable` به carrying amount فاکتور | ندارد / `non_cash` | `on_account_application.post` |
| On-account Application پرداخت تأمین‌کننده به فاکتور | `accounts_payable` به carrying amount فاکتور | `accounts_payable` به carrying amount سند on-account | ندارد / `non_cash` | `on_account_application.post` |
| تهاتر AR/AP همان Party | `accounts_payable` به carrying amount فاکتور خرید | `accounts_receivable` به carrying amount فاکتور فروش | ندارد / `non_cash` | `netting.post` |
| تهاتر پیش‌دریافت مشتری با پیش‌پرداخت تأمین‌کننده همان Party | `customer_advances` به carrying amount پیش‌دریافت | `supplier_advances` به carrying amount پیش‌پرداخت | ندارد / `non_cash` | `netting.post` |

در هر ردیف بالا، اختلاف carrying amount مبدأ و مقصد به `realized_fx_gain/loss` می‌رود؛ اگر نرخها یکسان باشند، خط FX ساخته نمی‌شود.

قواعد Allocation:

- `allocation_kind` شامل `direct | on_account_application | advance_application | netting` است.
- Direct Allocation هنگام Receipt/Payment انجام می‌شود، گردش وجه تکراری ندارد و مبنای تسویه، outstanding فاکتور است.
- On-account Application بعدی، سند Receipt/Payment علی‌الحساب را به فاکتور متصل می‌کند؛ مستقل از Advance است و TreasuryAccount تغییر نمی‌کند.
- On-account Receipt/Payment در AR/AP یک lot بدهکار/بستانکار ایجاد می‌کند؛ مبلغ قابل تخصیص آن فقط تا remaining amount همان سند است.
- Advance Application فقط Advance ↔ AR/AP را منتقل می‌کند و TreasuryAccount را تغییر نمی‌دهد.
- Netting فقط AR ↔ AP یا Customer Advance ↔ Supplier Advance را کاهش می‌دهد؛ دو Allocation متقابل دارد و مبلغ Event از Treasury Document خوانده می‌شود.
- جفت‌های «AP ↔ Customer Advance» و «Supplier Advance ↔ AR» در MVP Netting نیستند؛ آنها انتقال مانده بین دو بدهی یا دو دارایی‌اند و فقط در صورت نیاز، با قرارداد جداگانه `balance_reclassification` بررسی می‌شوند.
- مجموع Allocationهای فعال از remaining amount سند مبدأ، outstanding فاکتور مقصد و مانده قابل تخصیص Advance بیشتر نمی‌شود.
- هر Application در همان Store، Party و ارز اصلی است؛ سقف‌ها با lock و در Transaction کنترل می‌شوند.
- Allocation دارای `source_carrying_amount`, `target_carrying_amount`, `fx_gain_amount/fx_loss_amount` و snapshot نرخ مبدأ/مقصد است.

### ۱۰.۳ Transfer، Expense، Other Income و Capital

| رویداد | بدهکار | بستانکار | Treasury leg / cashflow | event |
|---|---|---|---|---|
| Transfer بین صندوق و بانک | GL مقصد `T(dst)` | GL مبدأ `T(src)` | دو leg / `internal_transfer` | `transfer.post` |
| کارمزد Transfer | `bank_fees_expense` | `T(dst)` یا `T(src)` | یک leg / `operating` | `expense.post` |
| Expense نقدی | حساب هزینه انتخاب‌شده؛ در صورت VAT، `vat_receivable` | `T` | یک leg / `operating` | `expense.post` |
| Expense غیرنقدی/تعهدی | حساب هزینه انتخاب‌شده؛ در صورت VAT، `vat_receivable` | `accrued_expenses` یا `accounts_payable` | ندارد / `non_cash` | `expense.post` |
| Other Income نقدی | `T` | `other_income`؛ در صورت VAT، `vat_payable` | یک leg / `operating` پیش‌فرض | `other_income.post` |
| Other Income غیرنقدی | `accounts_receivable` یا دارایی مربوط | `other_income`؛ در صورت VAT، `vat_payable` | ندارد / `non_cash` | `other_income.post` |
| Capital Contribution نقدی | `T` | `capital` | یک leg / `financing` | `capital_contribution.post` |
| Capital Withdrawal نقدی | `drawings` | `T` | یک leg / `financing` | `capital_withdrawal.post` |
| Capital Contribution غیرنقدی | دارایی مربوط، مانند `fixed_assets` | `capital` | ندارد / `non_cash` | `capital_contribution.post` |
| Capital Withdrawal غیرنقدی | `drawings` | دارایی مربوط | ندارد / `non_cash` | `capital_withdrawal.post` |
| برگشت پیش‌دریافت مشتری | `customer_advances` | `T` | یک leg / `operating` | `advance_receipt.reverse` |
| دریافت بازگشت پیش‌پرداخت تأمین‌کننده | `T` | `supplier_advances` | یک leg / `operating` | `advance_payment.reverse` |

Transfer در MVP بین TreasuryAccountهای هم‌Branch است و فقط یک JE دارد. Expense/Other Income/Capital Party مصنوعی ندارند؛ در صورت نیاز نقش Payee/Owner/Investor به‌صورت Dimension واقعی ثبت می‌شود.

### ۱۰.۴ چک، refund و POS

| رویداد | بدهکار | بستانکار | cashflow | event |
|---|---|---|---|---|
| ثبت Check بدون Receipt/Payment | — | — | بدون GL | عملیاتی |
| وصول چک دریافتی | بانک `T` | `checks_receivable` | از سند مبدأ، معمولاً `operating` | `check.settle` |
| خرج چک پرداختنی | `checks_payable` | بانک `T` | از سند مبدأ | `check.settle` |
| برگشت چک دریافتی | `accounts_receivable` یا `customer_advances` | `checks_receivable` | معکوس غیرنقدی | `check.bounce` |
| برگشت چک پرداختنی | `checks_payable` | `accounts_payable` یا `supplier_advances` | معکوس غیرنقدی | `check.bounce` |
| Refund مشتری پس از برگشت فروش | `accounts_receivable` | `T` | `operating` | `return_refund.post` |
| Refund تأمین‌کننده پس از برگشت خرید | `T` | `accounts_payable` | `operating` | `return_refund.post` |
| فروش POS | مثل فروش عادی: AR / Sales / VAT و COGS / Inventory | مثل فروش عادی | invoice-only / `non_cash` | `invoice.post` |
| تسویه Tender نقدی/کارت POS | `T` | `accounts_receivable` | `operating` | `receipt.post` |
| Tender نسیه POS | — | — | AR باقی می‌ماند | بدون JE اضافه |
| resolve چک POS | `checks_receivable` | `accounts_receivable` | `non_cash` | `receipt.post` |
| بستن شیفت POS با کسری صندوق | `misc_expense` = `L` | `T` = `L` | تعدیل غیرنقدی / `non_cash` | `pos_session.close` |
| بستن شیفت POS با مازاد صندوق | `T` = `G` | `misc_expense` = `G` | تعدیل غیرنقدی / `non_cash` | `pos_session.close` |

Check می‌تواند چند Treasury Document داشته باشد: Recognition، Settlement و Bounce. بنابراین رابطهٔ `CHECK ↔ TREASURY_DOCUMENT` یک‌به‌یک نیست و باید با `check_id` و `check_event` مدل شود.

### ۱۰.۵ تسویه ارزی در Receipt/Payment و Check

| رویداد | بدهکار | بستانکار | ملاحظه |
|---|---|---|---|
| Receipt ارزی با فاکتور | `T` به نرخ تسویه | AR به carrying amount فاکتور؛ `realized_fx_gain` در صورت سود | در صورت زیان، `realized_fx_loss` بدهکار می‌شود |
| Payment ارزی با فاکتور | AP به carrying amount فاکتور؛ `realized_fx_loss` در صورت زیان | `T` به نرخ تسویه | در صورت سود، `realized_fx_gain` بستانکار می‌شود |
| Recognition چک دریافتی ارزی | `checks_receivable` به نرخ recognition | AR به carrying amount فاکتور؛ خط FX در صورت نیاز | وجه به بانک منتقل نشده |
| Settlement چک دریافتی ارزی | بانک به نرخ settlement | `checks_receivable` به carrying amount؛ خط FX در صورت نیاز | کارمزد بانک جداگانه |
| Recognition چک پرداختنی ارزی | AP به carrying amount فاکتور؛ خط FX در صورت نیاز | `checks_payable` به نرخ recognition | بانک هنوز کاهش نکرده |
| Settlement چک پرداختنی ارزی | `checks_payable` به carrying amount | بانک به نرخ settlement؛ خط FX در صورت نیاز | کارمزد بانک جداگانه |

خط FX فقط اختلاف نرخ واقعی است. اختلاف ناشی از گرد کردن جداگانه به `currency_rounding_difference` می‌رود.

---

## ۱۱. Cash Flow Category

| Category | کاربرد | رفتار گزارش |
|---|---|---|
| `operating` | فروش/خرید، دریافت/پرداخت، Advance، refund، Expense، Other Income، کارمزد | ورود/خروج عملیاتی |
| `investing` | خرید/فروش دارایی ثابت یا سرمایه‌گذاری بلندمدت | ورود/خروج سرمایه‌گذاری |
| `financing` | آورده/برداشت سرمایه و وام | ورود/خروج تأمین مالی |
| `internal_transfer` | Transfer بین حساب‌های خزانه | خالص سازمانی صفر؛ حرکت هر حساب نمایش داده می‌شود |
| `non_cash` | Allocation، Advance Application، Netting، چک پیش از تسویه، سرمایه/درآمد/هزینه غیرنقدی، مغایرت POS، invoice-only | از جریان نقد حذف |
| `opening` | مانده اولیه نقد/بانک/کارت | مانده ابتدایی، نه ورود دوره |

قواعد:

1. فقط Treasury leg متصل به JE Line، Posted و دارای TreasuryAccount واقعی در Cash Flow وارد می‌شود.
2. Category روی leg است و با `journal_entry_line_id` قابل بازسازی است.
3. تسویه چک Category سند Recognition را ارث می‌برد؛ Bounce/Reversal علامت مخالف دارد.
4. Opening در inflow/outflow دوره نیامد و جداگانه در مانده ابتدایی نمایش داده می‌شود.
5. `internal_transfer` در جمع Operating/Investing/Financing آمدنی نمایش داده نمی‌شود.
6. گزارش دیگر به کد ثابت `1101/1102` وابسته نیست و از TreasuryAccount و GL Line ساخته می‌شود.

---

## ۱۲. اصلاحات لازم ERD هدف

موارد زیر باید در ERD هدف اعمال شوند:

1. `account_pack_items` و `store_account_packs` به مدل Account Pack اضافه شوند.
2. `accounts.is_contra` و `posting_policy` اضافه شود؛ فهرست ثابت `contra_account_codes` حذف شود.
3. یکتایی `account_mappings` به `(store_id, mapping_key)` تغییر کند.
4. `tax_account_mappings.store_id` و effectهای `expense`, `other_income` اضافه شوند.
5. `journal_entries.event_type` و event-key جدید اضافه شود.
6. `treasury_document_legs.journal_entry_line_id` اجباری برای leg Posted و یکتا باشد.
7. `treasury_documents.check_id/check_event` اضافه و رابطهٔ Check به Treasury Document یک‌به‌چند شود.
8. `treasury_allocations` فیلدهای `invoice_id nullable`, `source/counter_treasury_document_id`, `source/target_settlement_lot_id`, `allocation_kind`, `allocation_role`, `counter_allocation_id`, سه JE Line مربوط به مبدأ/مقصد/FX، carrying amount، نرخ‌های snapshot، `fx_gain_amount/fx_loss_amount` و `compatibility_key` بگیرد.
9. `journal_entry_line_inventory_movements` به ERD انبار/GL اضافه شود.
10. `journal_entry_lines` فیلدهای ارزی و snapshot mapping/version دریافت کند.
11. Opening تاریخی می‌تواند چند Batch سازگاری داشته باشد؛ invariant «یک Opening فعال» برای Opening جدید است و GL تاریخی تجمیع/بازنویسی نمی‌شود.
12. `open_items` و settlement lot/balance برای AR/AP، on-account و Advance اضافه شوند؛ `open_items.branch_id` اجباری است.
13. Dimension Valueهای source-backed و `document_party_roles.party_id` طبق P0-03 مدل شوند.
14. `accounts.subledger_kind` و `account_pack_items.subledger_kind` اضافه شوند.
15. `branches.valuation_method` (پیش‌فرض میانگین/FIFO)، `products.valuation_method_override` (فقط شناسایی ویژه برای کالای tracked) و قفل پس از اولین Movement Posted اضافه شوند.
16. `inventory_cost_layers`, `inventory_movement_cost_allocations` و `inventory_reservations` اضافه شوند؛ کد لات خودکار تولید شود.
17. `inventory_transfers` وضعیت‌های `draft/dispatched/in_transit/partially_received/received/cancelled/reversed` و فیلدهای بهای دقیق/تأیید مقصد بگیرد.
18. حساب `1109` و mapping `goods_in_transit` اضافه شوند.
19. Classهای `1100/1200/2100/3100/3200/4100/4200/5100/5200` و اصلاح `parent_id` معین‌ها اضافه شوند.
20. `party_adjustments` برای تعدیل AR/AP در سطح Party اضافه شود؛ Open Item Adjustment با `source_type=party_adjustment`.

---

## ۱۳. طرح فیزیکی Expand / Contract

### ۱۳.۱ مرحلهٔ ۰ — Preflight

- Backup کامل و ثبت checksum دیتابیس.
- اجرای read-only و توقف کوتاه نوشتن در cutover.
- baseline تعداد ردیف، جمع Dr/Cr، مانده حساب‌ها، AR/AP، Inventory و Allocation.
- بررسی تداخل کد، mapping، منبع JE تکراری و Openingهای چندگانه.
- اگر دادهٔ مبهم وجود دارد، قبل از backfill در گزارش quarantine ثبت شود.

### ۱۳.۲ مرحلهٔ ۱ — Expand حساب و mapping

migrationهای additive:

1. `account_packs`, `account_pack_items`, `store_account_packs`, `account_mappings`.
2. `accounts.is_contra`, `accounts.posting_policy`, `accounts.pack_item_id` nullable.
3. ایجاد Pack `BASE_IR@2.0.0`، ۹ Class، حساب `1109` و حساب‌های جدید فقط اگر کد موجود نیست.
4. backfill mapping برای هر Store؛ هیچ JE جدیدی ساخته نمی‌شود.
5. ثبت `mapping_version` و Audit تغییر Pack.

Gate: همهٔ mappingهای required معتبر، همهٔ حساب‌های تاریخی حفظ و مجموع GL بدون تغییر.

### ۱۳.۳ مرحلهٔ ۲ — Expand ارز، Dimension و هویت رویداد

1. `currencies`, `currency_rates`, `stores.base_currency_id`.
2. فیلدهای ارزی JE/Invoice/Treasury و `event_type` در JE.
3. `dimension_types`, `dimension_values`, `account_dimension_requirements`, `journal_entry_line_dimensions`.
4. `journal_entry_line_inventory_movements`.
5. snapshot mapping و Pack version روی JE Line.

Backfill ارز فقط با شواهد سند؛ در نبود شواهد، مبلغ تاریخی به‌عنوان base amount با نرخ ۱ و برچسب صریح migration ثبت می‌شود، نه به‌عنوان ارز اصلی حدس‌زده‌شده.

Gate: تراز GL، جمع حساب‌ها و تاریخ سندها بدون تغییر؛ Dimensionهای بدون شواهد در quarantine.

### ۱۳.۴ مرحلهٔ ۳ — Expand Treasury

1. `treasury_documents`, `treasury_document_legs`, `treasury_allocations`.
2. `compatibility_key` یکتا برای Receipt/Payment/Allocation قدیمی.
3. `journal_entry_id` یکتا برای هر Treasury Document.
4. `journal_entry_line_id` یکتا برای هر Treasury leg.
5. Allocationهای متقابل Netting و لینک Advance مبدأ.
6. Check، POS Tender و Return Refund به Treasury Document متصل شوند.

Backfill Receipt/Payment و Allocationها بدون ساختن JE. Settlement/Bounce چک فقط زمانی Treasury Document می‌شود که JE یا شاهد تاریخی معتبر وجود داشته باشد.

Gate: تعداد و مبلغ Receipt/Payment/Allocation، outstanding فاکتور، مانده Treasury و Cash Flow با baseline برابر باشد.

### ۱۳.۵ مرحلهٔ ۴ — Expand Opening

1. `opening_batches` با `opening_scope`، `opening_balance_lines`، `inventory_openings.opening_batch_id`.
2. backfill هر Opening JE موجود به Batch سازگاری با `opening_scope=legacy_compatibility` متصل به همان JE.
3. خطوط Balancing، شامل Retained Earnings تاریخی Inventory Opening، حفظ می‌شوند.
4. Openingهای جدید از مسیر یکپارچه استفاده می‌کنند.

اگر یک شعبه/سال هم Manual Opening و هم Inventory Opening تاریخی دارد، دو Batch سازگاری با JE اصلی خود حفظ می‌شوند؛ هیچ JE تاریخی ادغام یا حذف نمی‌شود. invariant یک Batch فعال فقط برای Opening جدید است.

Gate: تعداد/مبلغ Opening JE، مقدار و بهای Opening Inventory و خطوط Equity تاریخی بدون تغییر.

### ۱۳.۶ مرحلهٔ ۵ — Dual-write

منبع حقیقت:

- پیش از high-water mark: مدل legacy برای دادهٔ تاریخی.
- پس از high-water mark: مدل هدف برای همهٔ اسناد جدید؛ جدول legacy فقط projection سازگاری است و نباید مستقل نوشته شود.

قواعد:

- Service جدید در همان Database Transaction مدل هدف، projection legacy و Outbox را می‌نویسد.
- فقط یک مسیر GL مجاز است؛ dual-write به معنی دو JE نیست.
- idempotency key و source-event key در هر دو مسیر مشترک است؛ ثبت دوباره در compatibility path ممنوع است.
- Mapping و Dimension Requirement در posting جدید اجباری‌اند.
- reconciliation job تعداد، مبلغ، status، شماره سند و checksum مدل هدف/projection را مقایسه می‌کند.
- هر مغایرت، Cutover همان Store را متوقف و هشدار می‌دهد؛ اصلاح خودکار با ساختن JE دوم مجاز نیست.
- Feature flag مربوط به Cutover per-store است و با high-water mark زمان ثبت می‌شود.
- rollback پیش از Switch از legacy خوانده می‌شود؛ پس از Switch فقط forward-fix کنترل‌شده مجاز است.

### ۱۳.۷ مرحلهٔ ۶ — Switch

- Treasury Serviceها فقط مدل جدید را می‌خوانند/می‌نویسند.
- Cash Flow از Treasury leg و JE Line ساخته می‌شود.
- Opening و reversal کامل از مدل جدید استفاده می‌کنند.
- Reportهای GL، AR/AP، Inventory، VAT و Treasury parity سبز دارند.

### ۱۳.۸ مرحلهٔ ۷ — Contract

فقط پس از parity، backup و تأیید مالک محصول:

- حذف ستون/جدول compatibility Receipt/Payment Allocation.
- حذف resolver کدهای ثابت config و hard-codeهای گزارش.
- حذف ایندکس قدیمی source-event پس از پایدارشدن event key.
- deprecate کردن `requires_party` و `journal_entry_lines.party_id` پس از کامل‌شدن Dimension Party.
- حذف `users.role` و Entityهای قدیمی Party/RBAC به تسک‌های P0-03/P0-04 موکول است.

پیش از Switch، down migration جدیدها فقط در نبود دادهٔ target-only مجاز است. پس از Switch، rollback یا forward-fix کنترل‌شده است و حذف کور جداول جدید مجاز نیست.

---

## ۱۴. برنامهٔ Backfill

### ۱۴.۱ قواعد عمومی

1. backfill داده را منتقل می‌کند، نه سند مالی جدید.
2. تاریخ، رقم سند، actor و مبلغ تاریخی تغییر نمی‌کند.
3. هیچ Audit جعلی با نام کاربر یا تاریخ امروز ساخته نمی‌شود؛ اجرای backfill در `backfill_runs/backfill_rows` با منبع، هدف، checksum، نسخه و خطا ثبت می‌شود.
4. هر ردیف idempotent و قابل resume است؛ اجرای مجدد هیچ تغییر تازه‌ای ایجاد نمی‌کند.
5. دادهٔ بدون شواهد حدس زده نمی‌شود و به quarantine می‌رود.
6. backfill batchدار و Transactionدار است؛ برای MariaDB از lock/ high-water mark استفاده می‌شود.
7. baseline و نتیجه در هر Store به‌صورت جداگانه ثبت می‌شود.

### ۱۴.۲ نگاشت منابع

| منبع فعلی | مقصد | قاعده |
|---|---|---|
| accounts موجود | account_pack_items/materialized accounts | حفظ ID و code؛ فقط ایجاد حساب Missing |
| config default accounts | account_mappings | mapping per-store؛ تداخل متوقف |
| Receipt/Payment | treasury_documents | شماره، تاریخ، مبلغ، Party، status و JE موجود حفظ |
| Receipt/Payment Allocation | treasury_allocations | `direct`؛ بدون JE |
| Invoice/Receipt/Payment/Advance ارزی | settlement lots | نرخ و carrying amount فقط از snapshot تاریخی؛ نرخ مفقود quarantine |
| Receipt/Payment علی‌الحساب | on-account source lot | بدون تبدیل به Advance و بدون تغییر GL |
| Check Settlement/Bounce JE | Treasury Documentهای Check | event type فقط با شاهد تاریخچه/Audit |
| POS Tender نقدی/کارت/چک | Treasury Document | فقط Tender دارای اثر GL |
| Return Refund | Treasury Document | متصل به JE refund |
| GL Opening JE | opening_batch + lines با `legacy_compatibility` | همان JE؛ خطوط Balancing حفظ |
| Inventory Opening + JE | opening_batch سازگاری با `legacy_compatibility` | JE و credit Retained Earnings تاریخی حفظ |
| JE Line Party | Dimension Party | dual-write؛ snapshot از سند در صورت وجود |
| InventoryMovement | JE Line pivot | فقط Movement دارای شاهد GL؛ بقیه unlinked گزارش می‌شوند |
| Invoice Item VAT snapshot | Invoice Tax Line | نرخ/مبلغ snapshot؛ Tax Code مبهم quarantine |
| stores.currency | Currency پایه | `IRR` با نرخ ۱؛ `IRT` و کدهای نامشخص بدون تأیید صریح quarantine |
| واحد متنی محصول | Unit Registry | فقط نگاشت یکتا و بدون ابهام |

### ۱۴.۳ فرمان‌های طراحی‌شده

این فرمان‌ها در P0-02 ساخته نمی‌شوند، اما قرارداد اجرای P0-05 هستند:

```text
php artisan accounting:pack:apply BASE_IR --store=... --dry-run
php artisan accounting:backfill --store=... --stage=... --dry-run --batch-size=...
php artisan accounting:parity --store=... --baseline=...
```

هر فرمان non-dry-run باید run id، input hash، خروجی قابل ثبت و گزارش خطا تولید کند.

---

## ۱۵. طرح Parity Test

| ID | حوزه | معیار برابری |
|---|---|---|
| PAR-01 | GL | تعداد JE/Line، جمع Dr/Cr و مانده هر حساب/Store/Branch/Fiscal Year قبل و بعد برابر |
| PAR-02 | هویت سند | entry number، تاریخ، source، reversal و status بدون تغییر |
| PAR-03 | AR/AP | مانده Party و outstanding هر فاکتور قبل/بعد برابر |
| PAR-04 | Treasury | Receipt/Payment، مبلغ، status، Party، TreasuryAccount و allocation برابر |
| PAR-05 | Advance | GL Advance به‌تفکیک Party با مانده قابل تخصیص target تطبیق دارد |
| PAR-06 | Cash Flow | فقط وجه واقعی؛ Opening جدا؛ non-cash حذف؛ internal transfer خالص صفر |
| PAR-07 | Check | Recognition/Settlement/Bounce از JE تاریخی قابل بازسازی؛ تا تسویه بانک تغییر نکرده |
| PAR-08 | Inventory | تعداد Movement، مقدار، میانگین/بهای snapshot و ارزش هر Warehouse برابر |
| PAR-09 | Opening | هر JE تاریخی به یک Batch سازگاری متصل؛ خطوط Balancing حفظ |
| PAR-10 | VAT | Invoice Tax Line و GL VAT به‌تفکیک effect/دوره برابر |
| PAR-11 | Dimension | ۱۰۰٪ GL جدید Party/Warehouse/Treasury الزامی دارد؛ دادهٔ قدیمی بدون شواهد در quarantine |
| PAR-12 | Reversal | اصل immutable؛ JE معکوس متصل؛ GL، Movement و Settlement اثر خالص صفر |
| PAR-13 | Idempotency | اجرای مجدد backfill و posting هیچ ردیف/JE تکراری ایجاد نمی‌کند |
| PAR-14 | Request hash | کلید یکسان با payload متفاوت رد می‌شود |
| PAR-15 | Cross-DB | SQLite و MariaDB/MySQL با نتیجه منطقی یکسان؛ فقط تفاوت‌های فنی مستند |
| PAR-16 | Realized FX | source/target carrying amount و سود/زیان واقعی با GL تطبیق دارد؛ rounding جدا است |
| PAR-17 | Allocation caps | available original/base مبدأ و outstanding مقصد هم‌زمان کنترل می‌شوند |
| PAR-18 | Netting | فقط AR/AP یا Customer Advance/Supplier Advance پذیرفته می‌شود؛ reclassification رد می‌شود |
| PAR-19 | Opening scope | شعبه/انبار دیررس با تاریخ activation و zero-opening صحیح افتتاح می‌شود |
| PAR-20 | Dual-write | count + event identity + business uniqueness برابرند؛ double GL با اختلاف صفر هم تشخیص داده می‌شود |

Gate انتشار: هیچ اختلاف مالی صفرنشده، هیچ ردیف quarantine بدون تأیید صریح و هیچ خطای تکرار/idempotency مجاز نیست.

---

## ۱۶. معیار پذیرش P0-02

- [x] Coding چهاررقمی، بلوک‌ها، regex و قفل‌های immutable نهایی شد.
- [x] Account Pack اولیه با ۴۱ حساب و ۳۷ mapping key تعریف شد؛ نسخهٔ اصلاحی `BASE_IR@2.0.0` با ۵۱ حساب و ۳۸ mapping در بخش ۴ همین سند ثبت شد.
- [x] mapping خزانه، سرمایه، مالیات، Opening، Expense و Currency مشخص شد.
- [x] ماتریس Dr/Cr تمام عملیات فروش، خرید، مرجوعی، انبار، خزانه، Advance، Netting، Transfer، Capital، Opening و Closing نوشته شد.
- [x] سیاست ارز، Dimension، Cash Flow و reversal کامل تعیین شد.
- [x] اصلاحات فیزیکی ERD برای Pack، Netting، Check، GL leg و Movement مشخص شد.
- [x] طرح Expand/Contract، backfill و parity test بدون تغییر کد/schema مستند شد.
- [x] اصلاحات ممیزی realized FX، on-account، Netting، ارز پایه، Opening دیررس و Dual-write اعمال شد.
- [x] Print Agent، طراح فاکتور و ماژول‌های صنفی/تخصصی همچنان خارج از دامنه‌اند.
- [x] اصلاحیهٔ سه‌سطحی، ۵۱ حساب و ۳۸ mapping در `BASE_IR@2.0.0` اعمال شد.
- [x] قرارداد ارزش‌گذاری شعبه، لایه‌های هزینه، FIFO و شناسایی ویژه تأیید شد.
- [x] قرارداد پیش‌فروش/رزرو و انتقال بین شعب با کالای در راه تأیید شد.
- [x] قرارداد سند دستی فقط GL و ممنوعیت حساب کنترلی تأیید شد.
- [x] قرارداد ابطال چندزیرسیستمی و D-11/D-12 ثبت شد.

این تسک فقط طراحی است؛ هیچ migration، Seeder، Service یا رفتار runtime تغییر نکرده است.

---

## ۱۷. شواهد کد

- Coding و Seeder: `database/seeders/AccountSeeder.php`
- mapping فعلی: `config/accounting.php`
- قفل حساب: `app/Models/Account.php`
- posting و reversal: `app/Services/Accounting/PostingService.php`
- فروش و COGS: `app/Services/Sales/SalesService.php`
- برگشت فروش: `app/Services/Sales/SalesReturnService.php`
- خرید: `app/Services/Purchasing/PurchaseService.php`
- برگشت خرید: `app/Services/Purchasing/PurchaseReturnService.php`
- انبار: `app/Services/Inventory/InventoryService.php`
- شمارش و انتقال: `app/Services/Inventory/StockCountService.php`, `app/Services/Inventory/InventoryTransferService.php`
- Opening Inventory: `app/Services/Inventory/OpeningInventoryService.php`
- دریافت/پرداخت: `app/Services/Sales/CustomerReceiptService.php`, `app/Services/Purchasing/SupplierPaymentService.php`
- چک: `app/Services/Treasury/CheckSettlementService.php`
- POS: `app/Services/Pos/PosCheckoutService.php`
- refund: `app/Services/Returns/ReturnRefundService.php`
- Closing: `app/Services/Accounting/YearEndClosingService.php`
- Cash Flow فعلی: `app/Services/Reporting/CashFlowReportService.php`
- ERD هدف: `.codex/MVP-DOMAIN-MODEL-AND-ERD.md`
