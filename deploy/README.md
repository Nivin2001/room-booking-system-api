# تجهيز بنية النشر — Room Booking System

هذه الملفات قوالب تشغيل وليست إعدادًا جاهزًا لخادم بعينه. لم يتم تشغيل خدمة أو Scheduler أو Queue Worker، ولم يتم تطبيق Migration أو الاتصال بـ Stripe. لا تنسخ القيم الوهمية كما هي إلى خادم متاح للعامة.

## ما كشفته مراجعة التطبيق

- Laravel 12 يعرّف فحص الصحة `/up` في `bootstrap/app.php`. الفحص لا يثبت وحده اتصال قاعدة البيانات أو Redis أو Queue.
- المهام المجدولة حاليًا: `bookings:reminders` و`bookings:expire` كل دقيقة مع `onOneServer()` و`withoutOverlapping(5)`؛ و`refunds:reconcile --limit=100` كل دقيقة مع `withoutOverlapping(2)`. المصالحة تتطلب Redis lock مشتركًا، وقفل العملية الواحدة مدته 900 ثانية.
- `webhooks:prune` موجود بوضع Dry Run افتراضي، لكنه غير مجدول. خيار `--execute` يحذف فقط سجلات Webhook المعالجة الأقدم من فترة الاحتفاظ (الافتراضي 90 يومًا). أبقه يدويًا بعد مراجعة العدد والنسخة الاحتياطية؛ لا تضفه إلى cron بصيغة الحذف التلقائي.
- `SendBookingReminderJob` فريد لكل حجز لمدة ساعتين، ويعيد المحاولة خمس مرات بفواصل `[30, 60, 120, 300]` ثانية عند استخدام Queue فعلية. قالب العرض يضبط `QUEUE_CONNECTION=sync`: عندها تنفذ المهام التي تطلب Queue فورًا ضمن الطلب ولا تتوفر لها متانة Queue أو retries. لا تعتمد على هذا الإعداد للتذكيرات أو التعافي المالي.
- إعدادات Laravel الافتراضية تجعل Cache وQueue على قاعدة البيانات، بينما قالب العرض يختار Redis للـCache والجلسات و`sync` للـQueue. التطبيق يستخدم أقفال Redis صراحةً للمصالحة، و`onOneServer()` يحتاج مخزن Cache موزعًا مشتركًا؛ تأكد من تشغيل امتداد `phpredis` على PHP-FPM والـCLI معًا.
- إعداد Stripe في `config/services.php` يقرأ `STRIPE_SECRET` و`STRIPE_WEBHOOK_SECRET`. لا يقرأ مسار Checkout الحالي `STRIPE_KEY`؛ Checkout مستضاف من الخادم. استخدم Test Mode فقط في Staging، واضبط endpoint HTTPS الفعلي في Stripe Dashboard في مرحلة الإطلاق. لا تضع أسرارًا داخل ملفات إعدادات أو سجلات.
- التطبيق يخزن صور المساحات على قرص `public` (`storage/app/public`) ويحتاج رابط `public/storage` أو تخزينًا مشتركًا مناسبًا. لا تجعل ملفات المشروع أو `.env` متاحة من Document Root.
- المنطقة الزمنية في `config/app.php` مضبوطة حاليًا مباشرةً على `Asia/Gaza`، و`APP_TIMEZONE` غير مستخدم في هذا الملف. لذلك لا تضبط متغيرًا بهذا الاسم وتتوقع أن يغيّر الوقت؛ راجع اعتماد المشروع على هذا التوقيت قبل أي تعديل برمجي منفصل.

## حالة التحقق المعروفة

بحسب آخر تحقق محلي بتاريخ 2026-11-24: Laravel 12، PHP 8.4، و`composer audit` أظهر صفر advisories. الإصدارات المقفلة ذات الصلة هي `symfony/http-foundation`, `symfony/http-kernel`, و`symfony/routing` عند `7.4.23`، و`symfony/yaml` عند `8.1.11`. نتائج مجموعات التحقق المنفصلة: Full local regression suite: 303 passed, 1 skipped, 2,423 assertions؛ Demo account concurrency tests: 12 passed, 170 assertions؛ TiDB compatibility tests: 12 passed, 351 assertions. هذه نتائج تشغيلات منفصلة وليست نتيجة تشغيل واحد. الاختبار المتخطّى يحتاج تكامل Stripe/DB؛ لم يُنفذ اتصال Stripe حقيقي.

هذه نتائج البيئة المحلية وليست تحققًا على Ubuntu. لم يُختبر Nginx أو PHP-FPM أو Supervisor أو Redis أو MySQL أو بناء الأصول على Linux/WSL، ولم يتم نشر التطبيق. أعد فحوص Composer والاختبارات على نسخة Linux معزولة قبل Staging. ملف `package-lock.json` موجود بإصدار lockfile 3، ومتطلبات الحزم في قسم الجذر تطابق `package.json`؛ لكن `npm ci` و`npm run build` لم يُختبرا بعد.

## متطلبات الخادم

1. Linux مدعوم من مزودك، Nginx، PHP-FPM، Composer، MySQL، Redis، Supervisor، وNode.js/npm لبناء أصول Vite. لم أفترض توزيعة أو أسماء خدمات أو مسارات Socket.
2. استخدم PHP 8.4.1 أو أحدث ليتوافق مع متطلبات بعض الاعتماديات المقفلة في `composer.lock`. قيمة PHP العامة في `composer.json` أوسع من الحد الأدنى الفعلي؛ تحقق من PHP CLI وPHP-FPM باستخدام `composer check-platform-reqs` على نسخة Staging.
3. ثبّت امتداد `redis` المتوافق مع إصدار PHP-FPM وCLI، وامتدادات PHP التي يطلبها Composer. تحقق على الخادم بالأوامر `php -v`, `php -m`, `php --ri redis`, و`composer check-platform-reqs`، ثم كرر الفحص لمفسر PHP-FPM نفسه.
4. استخدم MySQL 8 متوافقًا مع مخطط التطبيق، ومستخدم قاعدة محدود الصلاحيات على قاعدة التطبيق. لا تستخدم حساب root من Laravel.
5. خصص Redis موثوقًا مع مصادقة/TLS عند الحاجة، وشبكة غير عامة، وسعة ومراقبة. جميع عقد التطبيق في البيئة الواحدة يجب أن تستخدم مخزن Cache/Redis مشتركًا وبادئة مفاتيح واحدة خاصة بالتطبيق والبيئة كي تعمل الأقفال الموزعة. اضبط `REDIS_PREFIX` بقيمة فريدة لكل بيئة، مثل `room-booking-local:`, و`room-booking-staging:`, و`room-booking-production:`. تتشارك عقد البيئة الواحدة البادئة نفسها، ولا تستخدمها بيئة أخرى. يعزل `REDIS_PREFIX` مفاتيح Redis العامة، بما فيها Queue والجلسات والأقفال؛ أما `CACHE_PREFIX` فيعزل مفاتيح Laravel Cache أيضًا. أرقام قواعد Redis (`REDIS_DB` و`REDIS_CACHE_DB`) طبقة فصل إضافية وليست بديلًا عن بادئة فريدة.

## Environment والأسرار

`deploy/.env.production.example` قالب Demo بلا مفاتيح أو كلمات مرور فعلية. يضبط `LOG_CHANNEL=stderr` كي تظهر سجلات Laravel ضمن سجلات الحاوية، و`LOG_LEVEL=info`. أنشئ ملف البيئة الحقيقي خارج Document Root ومن Secret Manager، واضبط الملكية والصلاحيات كي يقرأه PHP-FPM فقط. أنشئ `APP_KEY` على الخادم المقصود عبر الإجراء المعتمد؛ لا تعِد توليده بعد بدء استخدام الجلسات أو البيانات المشفرة.

يستخدم قالب العرض `DEMO_MODE=true` و`MAIL_MAILER=array`. وضع Demo ينشئ هوية Customer اصطناعية مستقلة لكل جلسة، ولا يرسل أو يسجل بريدًا؛ كما يعطّل التسجيل واستعادة كلمة المرور وإعادة التحقق وتغيير كلمة مرور حساب Demo وتسجيل API. لا تنشر حساب Customer أو Staff مشتركًا. يسمح دخول مالك المشروع عبر الويب فقط عندما تطابق قيمة `DEMO_OWNER_EMAIL` حساب Admin خاصًا. عند إنشاء Admin اختياريًا عبر `RoomBookingDemoSeeder`، مرّر بريده وكلمة مروره عبر أسرار التشغيل `ROOM_BOOKING_DEMO_ADMIN_EMAIL` و`ROOM_BOOKING_DEMO_ADMIN_PASSWORD`، واجعل `DEMO_OWNER_EMAIL` مطابقًا للبريد؛ يرفض Seeder أي عدم تطابق ولا يغيّر كلمة مرور حساب قائم. لا تضع القيم في Git ولا تشارك بيانات الدخول. ينشئ Seeder أربع مساحات وفئات فقط، مع حساب فهرس داخلي غير قابل للدخول عند غياب Admin؛ ولا ينشئ حسابات Staff/Customer مشتركة أو حجوزات/مدفوعات تجريبية قديمة.

`MAIL_MAILER=array` يتخلص من الرسائل بدل إرسالها أو تدوينها. لذلك لا تستخدمه خارج Demo إذا كان المستخدمون يحتاجون التحقق أو استعادة الحساب؛ في `DEMO_MODE=false` اضبط Mailer خاصًا فعليًا قبل فتح التسجيل العام. لا تستخدم `MAIL_MAILER=log` مع روابط تحقق أو استعادة صالحة.

ابدأ بـStaging منفصل: قاعدة بيانات، Redis prefix، نطاق، بريد، ومفاتيح Stripe Test Mode. إعدادات Stripe الفعلية هي `STRIPE_SECRET` و`STRIPE_WEBHOOK_SECRET`. مفتاح النشر من نوع Test يكون في Staging فقط، ولا تستخدم Live credentials حتى اعتماد إطلاق منفصل. لا تنشئ Endpoint عامًا محليًا أو تستخدم Stripe CLI كبديل لإعداد Webhook إنتاجي.

القالب يضبط `SESSION_DRIVER=redis` و`SESSION_STORE=redis` مع `SESSION_ENCRYPT=true` و`SESSION_SECURE_COOKIE=true`، لذلك يلزم Redis متاح عبر TLS قبل تشغيل الموقع. اضبط `APP_URL` على عنوان HTTPS الفعلي. لا تخزن `.env` في Git أو ضمن Document Root.

## Nginx وPHP-FPM وHTTPS

القالب `deploy/nginx/room-booking.conf` يخدم مجلد `public` فقط، يحصر تنفيذ PHP في `index.php`، ويرفض المسارات الداخلية والملفات المخفية. يحوّل HTTP إلى اسم النطاق الأساسي الثابت بدل استخدام ترويسة `$host`، ويرفض المضيفات غير المعروفة على HTTP وTLS. استبدل كل ظهور لـ`booking.example.invalid` بمضيفك الأساسي ومسارات المشروع وPHP-FPM Socket وشهادات TLS وفق الخادم. كتلة رفض TLS تستخدم `ssl_reject_handshake` وتتطلب Nginx 1.19.4 أو أحدث. افحص الإعداد قبل إعادة تحميل الخدمة بـ`nginx -t`؛ لم يُجرَ هذا الفحص على Linux بعد.

استخدم TLS 1.2/1.3 وشهادة موثوقة وتجديدًا آليًا مراقبًا. اضبط reverse proxy وLaravel `TrustProxies` فقط وفق بنية موثقة؛ لا تثق بكل proxies. اجعل حد رفع Nginx متسقًا مع تحقق التطبيق (صور حتى 5 MB حاليًا). لا تفعّل `autoindex`.

## صلاحيات الملفات والوسائط

- اجعل ملفات الإصدار مملوكة لمستخدم نشر، وغير قابلة للكتابة من PHP-FPM.
- اسمح لمستخدم PHP-FPM/Queue بالكتابة فقط إلى `storage/` و`bootstrap/cache/` ومجلدات الوسائط المشتركة. لا تستخدم `chmod 777`.
- أنشئ `public/storage` عبر `php artisan storage:link` لكل إصدار/الربط المشترك بحسب استراتيجية النشر. تأكد من أن الرابط لا يكشف ملفات خاصة.
- احتفظ بوسائط المستخدمين خارج الإصدار واجعلها مشتركة بين الإصدارات. النسخ الاحتياطية لقاعدة البيانات لا تحتوي هذه الملفات تلقائيًا.

## Queue Worker وRetries

`deploy/supervisor/room-booking-worker.conf` نموذج لعاملين متوازيين على Queue `default`. ملفات العمال مقيّدة بتدوير Supervisor الداخلي عند 20 MB والاحتفاظ بعشر نسخ. ابدأ بعاملين ثم اضبط العدد حسب زمن الانتظار والموارد ومعدل الرسائل. المهام الطويلة تحتاج قياسًا قبل زيادة العمال.

الإعدادات المقترحة متوافقة: Worker `--timeout=120`، و`REDIS_QUEUE_RETRY_AFTER=180` (أكبر من timeout)، وSupervisor `stopwaitsecs=150` (أكبر من timeout). Jobs تحمل إعدادات المحاولات/backoff الخاصة بها؛ لا تعتبر `--tries=5` بديلًا عنها. بعد كل إصدار نفّذ `php artisan queue:restart` لإخراج العمال تدريجيًا، وراقب حالة Supervisor و`php artisan queue:failed` وأزمنة الانتظار والفشل. لا تستخدم `queue:listen` في الإنتاج.

تحقق قبل التشغيل من وجود جدول `failed_jobs` إذا كان `QUEUE_FAILED_DRIVER=database-uuids`، ومن جدول `jobs` إن اخترت Queue قاعدة البيانات بدل Redis. لا تشغّل Queue على بيئة الاختبار أو العرض باستخدام إعدادات الإنتاج.

## Scheduler والأقفال

شغّل Scheduler على مضيف واحد فقط، مع cron كل دقيقة، مثل:

```cron
* * * * * cd /srv/room-booking-api/current && /usr/bin/php artisan schedule:run >> /var/log/room-booking/scheduler.log 2>&1
```

المسار والمفسر ومجلد السجل أمثلة ويجب استبدالها. `deploy/logrotate/room-booking-scheduler` نموذج تدوير يومي لسجل Scheduler مع الاحتفاظ بأربعة عشر يومًا؛ راجع المسار والمستخدم والمجموعة قبل تثبيته. أنشئ مجلد `/var/log/room-booking` بصلاحيات تسمح لمستخدم Scheduler بالكتابة ولمدير Supervisor بإنشاء سجلات العمال. مثال يحتاج تكييفًا مع حسابات المضيف:

```sh
sudo install -d -o root -g room-booking -m 2770 /var/log/room-booking
sudo install -d -o room-booking -g room-booking -m 2770 /srv/room-booking-api/shared/storage/logs
```

يحتاج مجلد سجلات Laravel المشترك صلاحية كتابة لمستخدمي PHP-FPM وQueue؛ نسّق المجموعة وumask حسب حسابات الخدمة، ولا تستخدم `chmod 777`. `onOneServer()` لا يمنع التكرار عبر عقد مختلفة إلا إذا كانت Cache Locks مشتركة وRedis متاحًا. احتفظ بمهلة التداخل الحالية: خمس دقائق للتذكيرات والانتهاء ودقيقتان للمصالحة. لا تشغّل Scheduler كاملًا من أكثر من مضيف دون مخزن Cache مشترك.

تحقق بعد إعداد Staging بـ`php artisan schedule:list`، ثم اختبر التشغيل والمخرجات في نافذة مراقبة. لم يتم تشغيل هذه الأوامر ضمن هذه المهمة. راقب المهام الفاشلة ومعدل تراكم RefundOperations غير المحسومة. لا تضف `webhooks:prune --execute` إلى Scheduler؛ شغّل Dry Run أولًا، راجع العدد والاحتفاظ والنسخة الاحتياطية، واجعل أي حذف إجراءً منفصلًا معتمدًا.

## نشر إصدار وترحيلات قاعدة البيانات

مدير الحزم المستخدم هو npm: المشروع يحتوي `package.json` وسكربتات Vite و`package-lock.json` بإصدار lockfile 3 ومتطلبات جذرية متطابقة مع manifest. لم يُثبت ذلك أن التثبيت قابل لإعادة الإنتاج عمليًا؛ تحقق في نسخة Linux معزولة باستخدام `npm ci` ثم `npm run build` قبل Staging. يجهز `RoomBookingDemoSeeder` أربع مساحات وفئات، ولا ينشئ حجوزات أو Payments تجريبية أو حسابات Staff/Customer مشتركة. ينشئ حساب فهرس داخليًا عشوائي كلمة المرور عند غياب Admin، أو يستخدم Admin موجودًا/اختياريًا عند توفير `ROOM_BOOKING_DEMO_ADMIN_EMAIL` و`ROOM_BOOKING_DEMO_ADMIN_PASSWORD` المطابقين لـ`DEMO_OWNER_EMAIL`. لا تُعرض أسرار الحساب في مخرجات Seeder ولا يُستبدل سر حساب موجود عند إعادة التشغيل. على قاعدة جديدة شغّل هذا الـSeeder باسمه الصريح فقط؛ لا تشغّل `DatabaseSeeder` الافتراضي لأنه ينشئ `Test User`. لا تشغّل Seeder على استضافة عامة قبل مراجعة البيانات وضبط أسرار حساب المالك وعدم مشاركة حسابات Staff. نفّذ في Staging أولًا وبنفس PHP والامتدادات وإعدادات Redis/Queue المقصودة:

```sh
composer install --no-dev --prefer-dist --optimize-autoloader
npm ci
npm run build
php artisan config:cache
php artisan view:cache
php artisan migrate:status
```

لا تستخدم `composer setup` في الإنتاج: Script المشروع ينشئ `.env` ويولد مفتاحًا ويشغل كل migrations. قبل migrations:

1. راجع الملفات التي ستُطبق وخطة التوافق/التراجع، وخذ نسخة احتياطية كاملة لقاعدة البيانات ووسائطها.
2. تحقق من قاعدة الاتصال من نفس إعداد الإصدار، ومن اسم قاعدة الهدف صراحةً.
3. اختبر استعادة النسخة إلى قاعدة مستقلة. لا تفترض أن MySQL DDL قابل للتراجع.
4. شغّل migration المعتمدة فقط في نافذة التغيير؛ لا تستخدم `migrate:fresh` أو `db:wipe` أو Seeders.
5. أعد تشغيل العمال بـ`queue:restart`، ثم تحقق من المسارات والصحة والسجلات والمهام.

لا تضف `route:cache` إلى الإجراء حتى يثبت توافق جميع Routes في الإصدار المراد نشره. استخدم إصدارًا ذريًا/قابلًا للعودة، ولا تمسح مجلد الإصدار السابق قبل التحقق. لا تستخدم `composer setup` في الإنتاج لأنه ينشئ `.env` ويولّد مفتاحًا ويشغّل migrations.

## تحقق محلي على Ubuntu/WSL ثم Staging

ابدأ بنسخ العمل الحالية إلى نظام ملفات Linux في WSL، مع استبعاد `.env` والاعتماديات المولّدة. تأكد أن مجلد الوجهة جديد أو فارغ قبل النسخ؛ لا تستخدم `--delete`:

```powershell
wsl --status
wsl -d Ubuntu
```

```sh
mkdir -p ~/src/room-booking-api
rsync -a --exclude='.env' --exclude='vendor/' --exclude='node_modules/' --exclude='public/build/' \
  /mnt/c/laragon/www/room-booking-api/ ~/src/room-booking-api/
cd ~/src/room-booking-api
lsb_release -ds
```

تحقق من توفر الحزم قبل تثبيتها. على Linux افحص `php -v` و`php -m` و`php --ri redis` و`php --ri pdo_mysql`، ثم `composer validate --strict` و`composer check-platform-reqs` و`composer audit`. كرر فحص PHP للـFPM، لا للـCLI فقط. ثبّت التبعيات في النسخة المعزولة، ثم شغّل `npm ci` و`npm run build` بعد التأكد من وجود lockfile صالح. افحص PSR-4 وحالة ملفات المسارات على Linux، ثم شغّل الاختبارات فقط على قاعدة اختبار معزولة وبعد التحقق من `SELECT DATABASE()`.

بعد نجاح تحقق WSL، كرر الفحوص على Staging فعلي: `nginx -t`، والتحقق من إعداد Supervisor، وصلاحيات التخزين ورابط `public/storage`، واتصال MySQL وRedis، وHTTPS، وتدوير سجلات Laravel وSupervisor وScheduler، وحالة Queue وScheduler. تظل أسماء النطاقات والشهادات والمقابس والحزم وسلوك PHP-FPM افتراضات إلى أن تُفحص على المضيف الهدف. لا تشغّل الخدمات أو migrations أو Stripe كجزء من الفحص الساكن.

## نسخ احتياطي واستعادة

استخدم أداة MySQL المعتمدة مع `--single-transaction` لقواعد InnoDB، واحفظ المخطط والبيانات والمشغلات والإجراءات/الأحداث إذا كانت مستخدمة. خزّن بيانات الاعتماد عبر ملف عميل محمي أو مدير أسرار، لا في وسيطات سطر الأوامر أو سجل shell. شفّر النسخة وانقلها إلى تخزين منفصل عن الخادم، واضبط الاحتفاظ والتنبيه على فشل النسخ.

انسخ ملفات الوسائط المشتركة على نحو مستقل ومتسق. اختبر الاستعادة دوريًا في قاعدة/مسار معزول، ثم تحقق من أعداد الجداول والعلاقات وسلامة الملفات. وثّق RPO/RTO واعتماد الاستعادة. لا تستعد فوق قاعدة حية دون موافقة وخطة تحويل واضحة.

## فحوص ما بعد النشر والتنبيه

- اجعل `/up` متاحًا لفحص بسيط عبر Load Balancer، مع حماية تفاصيل الاعتماديات. لا تعرض صفحة تشخيص تكشف أسماء قواعد أو إعدادات أو أسرار.
- أجرِ فحوصًا داخلية منفصلة لاتصال MySQL وRedis، وسلامة Cache Locks، وحالة Supervisor، وآخر تشغيل Scheduler، وفشل Queue، وأخطاء PHP-FPM/Nginx.
- راقب 5xx، استهلاك الذاكرة/المعالج، اتصالات قاعدة البيانات، زمن Queue، فشل البريد، Webhook responses وتكرار/تأخر الأحداث، وعمليات Refund غير المحسومة.
- Webhook Stripe يجب أن يصل إلى HTTPS endpoint `/api/v1/stripe/webhook`، مع signing secret من البيئة المقصودة. راقب التوقيع ونتائج المعالجة دون تسجيل محتوى العميل أو الأسرار.
- اختبر في Staging تسجيل الدخول والصلاحيات والحجز والتوفر والتنبيهات ومسارات Checkout/Webhook/Refund بأدوات Stripe Test Mode فقط بعد موافقات المراحل المخصصة. لا تستخدم صفحة نجاح Checkout كدليل دفع.

## Docker على Render Free

يستخدم `Dockerfile` متعدد المراحل: Node 22 مع `npm ci` و`npm run build`، ثم PHP 8.4-FPM مع Composer production dependencies، وينتهي بصورة PHP-FPM وNginx وSupervisor. PHP extensions المطلوبة في صورة التشغيل تشمل `curl`, `exif`, `mbstring`, `pdo_mysql`, `pcntl`, `redis`, و`zip`؛ امتدادات PHP الأساسية المطلوبة بالقفل يجب أن تنجح أيضًا في `composer check-platform-reqs`. اربط Render Health Check بالمسار `/up`.

أنشئ Render Web Service بنوع Runtime = Docker وخطة Free، واربطه بالفرع والإصدار المعتمدين. أدخل متغيرات القالب كـEnvironment Variables في لوحة Render، واجعل القيم الحساسة من نوع Secret. تستخدم الصورة المنفذ `PORT` الذي توفره Render وتربط Nginx على `0.0.0.0`؛ لا تثبّت منفذًا داخليًا بديلًا. لا تشغّل خدمة Background Worker أو Scheduler ضمن هذا الإعداد المجاني.

لا تُنسخ ملفات البيئة أو `vendor` أو `node_modules` أو الاختبارات أو قواعد SQLite أو سجلات/صور التخزين المحلية إلى Docker build context. لا يشغّل Entrypoint migrations أو seeders أو Scheduler أو Refund Reconciliation. لا تُشغّل migrations أو seeders تلقائيًا عند Deployment أو إعادة تشغيل الحاوية؛ طبّق migrations المعتمدة يدويًا على قاعدة Staging الجديدة من بيئة آمنة بعد مراجعتها، قبل توجيه حركة المستخدمين إليها.

### متغيرات Render المطلوبة

- Laravel: `APP_ENV=production`, `APP_DEBUG=false`, `APP_KEY`, و`APP_URL` بعنوان HTTPS الذي يعرضه Render. يضبط قالب Portfolio `DEMO_MODE=true` و`DEMO_MAX_ACCOUNTS=100`؛ يسمح فقط لحساب Admin المطابق لـ`DEMO_OWNER_EMAIL` بتسجيل دخول عادي.
- MySQL/TiDB: `DB_CONNECTION=mysql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, و`DB_PASSWORD`. اضبط `MYSQL_ATTR_SSL_CA=/etc/ssl/certs/ca-certificates.crt` في صورة Docker؛ يفعّل إعداد PDO التحقق من شهادة الخادم عند وجود CA، مع الحفاظ على اتصال MySQL المحلي بلا TLS عندما لا يُحدد CA. لا تتجاوز التحقق من الشهادة.
- Upstash Redis: اضبط `REDIS_CLIENT=phpredis`, `REDIS_URL=rediss://default:<URL_ENCODED_PASSWORD>@<UPSTASH_HOST>:6379/0`, `REDIS_DB=0`, `REDIS_CACHE_DB=0`, و`CACHE_STORE=redis`. اجعل `REDIS_PREFIX` و`CACHE_PREFIX` ثابتين وفريدين لهذا التطبيق والبيئة، ولا تشاركهما مع بيئة أخرى.
- الجلسات: `SESSION_DRIVER=redis`, `SESSION_STORE=redis`, `SESSION_ENCRYPT=true`, `SESSION_SECURE_COOKIE=true`, و`SESSION_HTTP_ONLY=true`. لا تحتاج هذه الإعدادات Migration لجدول sessions.
- Queue والبريد للعرض: `QUEUE_CONNECTION=sync`, `QUEUE_WORKER_ENABLED=false`, و`MAIL_MAILER=array`. Queue sync ينفذ مستمعي `ShouldQueue` فورًا داخل الطلب، بلا تخزين دائم أو retries؛ Mailer array يتخلص من الرسائل دون إرسالها أو تسجيل روابطها.
- السجلات والتطبيق: `APP_ENV=production`, `APP_DEBUG=false`, `LOG_CHANNEL=stderr`, و`LOG_LEVEL=info`، إضافة إلى `APP_KEY` و`APP_URL` والأسرار المطلوبة عبر Render Secret Environment Variables.
- Stripe Test Mode فقط في Demo: اضبط `STRIPE_SECRET` بمفتاح `sk_test_` أو `rk_test_` و`STRIPE_WEBHOOK_SECRET` من Webhook endpoint الخاص بـTest Mode عبر Secrets في Render. يوقف التطبيق Checkout/استعلامات Stripe/Refund إذا كان Demo مفعّلًا والمفتاح ليس Test، ويرفض Webhooks الحية أو غير المعلّمة قبل تسجيلها. لا تضع القيم في ملفات المشروع أو Docker build args، ولا تستخدم حسابًا أو Endpoint حيًا.
- البريد ووضع Demo: التسجيل العام وForgot/Reset Password وVerification Resend وتسجيل API معطل في Demo Mode. زر «جرّب النسخة التجريبية» ينشئ Customer منفصلًا ومؤكدًا لكل جلسة، بحد إجمالي افتراضي 100 حساب وحدود طلبات لكل IP. الحسابات التجريبية تبقى في قاعدة البيانات؛ عند بلوغ الحد يلزم تنظيف قاعدة Demo يدويًا بعد مراجعة البيانات، ولا يُحذف أي حساب تلقائيًا. لا توفّر بيانات Staff/Admin للزوار. في الوضع العادي `DEMO_MODE=false` تبقى قواعد المصادقة المعتادة، ويلزم Mailer فعلي للتحقق وإعادة التعيين.
- لا تفعّل Queue Worker في إعداد العرض الحالي. إذا غُيّر الإعداد مستقبلًا إلى Queue دائمة، يلزم تشغيل عامل موثوق ومراقب خارج دورة حياة Web Service المجانية؛ لا تعتمد على عامل داخل خدمة Render التي قد تنام.

### حدود الخطة المجانية

اترك Scheduler وRefund Reconciliation معطلين في Render Free. الحجوزات الآمنة المنتهية تُنهى عند طلب إتاحة الفترة نفسها أو محاولة إنشاء حجز متداخل، بحد أقصى 100 مرشح لكل طلب؛ لذلك لا يعتمد تحرير المواعيد الآمنة على استيقاظ Scheduler. التذكيرات ومصالحة RefundOperations لا تعمل دوريًا؛ راجع `bookings:recovery-report` يدويًا، ولا تعتبر الدفع/الاسترداد المجهول محسومًا بمرور الوقت. الحجوزات ذات Payment/Checkout غير المحسوم تبقى حاجزة وتحتاج أدلة Recovery أو مراجعة بشرية. لا تفعّل الأمر المالي الدوري إلا بعد اعتماد بيئة Queue/Worker مستمرة ومراقبة ومراجعة العمليات القديمة. Render Free يوقف Web Service بعد 15 دقيقة من الخمول، وقد يستغرق بدءه التالي نحو دقيقة، ولا يوفر Background Worker مجانيًا منفصلًا.

نظام الملفات مؤقت: ملفات `storage/app/public` ورابط `public/storage` يُنشآن عند بدء الحاوية، لكن الملفات المرفوعة تضيع عند إعادة التشغيل أو السكون أو إعادة النشر. لا تعتمد عليه لحفظ وسائط دائمة؛ استخدم تخزينًا خارجيًا دائمًا قبل اعتبار رفع الصور ميزة متاحة في Live Demo. لا يُنشئ البناء أي بيانات Demo.

### اختبار محلي عند توفر Docker Engine

```sh
docker build -t room-booking-render .
docker run --rm -p 10000:10000 -e PORT=10000 --env-file .env.local room-booking-render
```

استخدم ملف بيئة محليًا مستثنى من Git يحتوي إعدادات قاعدة اختبار منفصلة وخدمات خارجية اختبارية. لا تشغّل migrations تلقائيًا عند بدء الحاوية. افحص `/up`، وراجع سجلات Nginx وPHP-FPM، ثم اختبر اتصال MySQL/Redis وStripe Test Mode يدويًا بعد إعداد Staging. لم يُنفذ بناء أو تشغيل Docker في بيئة Windows الحالية إذا كان Docker Engine غير متاح.

## حدود هذه المرحلة

لم يُختبر Nginx أو PHP-FPM على Linux، ولم تُشغّل خدمة أو Queue أو Scheduler، ولم يُنفذ اتصال Stripe أو Migration أو Backup حي. أسماء sockets والخدمات ومسارات الشهادات وحسابات النظام أمثلة غير مؤكدة حتى تُراجع على الخادم المستهدف.
