<?php

namespace App\Services\Ai;

use App\Models\Account;
use App\Models\User;
use App\Services\Accounting\AccountingService;
use App\Services\Ai\Contracts\AiDriverInterface;
use App\Services\Ai\Drivers\GeminiDriver;
use App\Services\Ai\Drivers\OpenAiCompatibleDriver;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class AiServiceManager
{
    protected array $drivers = [];

    /**
     * Short-term conversation context set by TelegramBotService for the current message turn.
     *
     * @var array<int, array{user?: string, assistant?: string, journal_number?: ?string}>
     */
    public static array $activeConversationContext = [];

    /**
     * Resolve the AI driver instance.
     */
    public function driver(?string $name = null): AiDriverInterface
    {
        $name = $name ?: config('ai.default', 'deepseek');

        if (isset($this->drivers[$name])) {
            return $this->drivers[$name];
        }

        $config = config("ai.providers.{$name}");

        if (! $config) {
            throw new InvalidArgumentException("AI Provider [{$name}] is not configured in config/ai.php.");
        }

        $driverType = $config['driver'] ?? 'openai_compatible';
        $timeout = (int) ($config['timeout'] ?? config('ai.timeout', 90));

        if ($driverType === 'gemini') {
            $this->drivers[$name] = new GeminiDriver(
                baseUrl: $config['base_url'],
                apiKey: $config['api_key'] ?? '',
                model: $config['model'] ?? 'gemini-3.5-flash-lite',
                timeout: $timeout,
                supportsVision: (bool) ($config['supports_vision'] ?? true)
            );
        } else {
            $this->drivers[$name] = new OpenAiCompatibleDriver(
                baseUrl: $config['base_url'],
                apiKey: $config['api_key'] ?? '',
                model: $config['model'] ?? 'deepseek-chat',
                timeout: $timeout,
                supportsVision: (bool) ($config['supports_vision'] ?? false)
            );
        }

        return $this->drivers[$name];
    }

    /**
     * Process natural language message via the configured AI provider.
     *
     * @param  array<int, array{user?: string, assistant?: string, journal_number?: ?string}>  $conversationContext
     */
    public function processMessage(string $userMessage, ?string $provider = null, array $conversationContext = []): array
    {
        $driver = $this->driver($provider);
        $systemPrompt = $this->buildSystemPrompt();
        $tools = $this->getToolsSchema();

        if (empty($conversationContext) && ! empty(self::$activeConversationContext)) {
            $conversationContext = self::$activeConversationContext;
        }

        $effectiveMessage = $userMessage;
        if (! empty($conversationContext)) {
            $contextLines = [];
            foreach ($conversationContext as $turn) {
                $u = trim((string) ($turn['user'] ?? ''));
                $a = trim((string) ($turn['assistant'] ?? ''));
                $j = trim((string) ($turn['journal_number'] ?? ''));
                $line = "- User: \"{$u}\"";
                if ($j !== '') {
                    $line .= " [No. Jurnal: {$j}]";
                }
                if ($a !== '') {
                    $shortA = mb_substr(preg_replace('/\s+/', ' ', strip_tags($a)), 0, 220);
                    $line .= "\n  Bot: \"{$shortA}\"";
                }
                $contextLines[] = $line;
            }

            $effectiveMessage = "--- KONTEKS PERCAKAPAN SEBELUMNYA (URUTAN KRONOLOGIS) ---\n"
                .implode("\n", $contextLines)
                ."\n--- AKHIR KONTEKS ---\n\n"
                ."Pesan Terbaru Pengguna:\n{$userMessage}";
        }

        return $driver->chat($systemPrompt, $effectiveMessage, $tools);
    }

    /**
     * Extract receipt text and process financial transaction using Hybrid OCR pipeline.
     */
    public function processReceiptImage(string $imageBytes, string $mimeType = 'image/jpeg', ?string $caption = null): array
    {
        $ocrMode = config('ai.ocr_mode', 'gemini');
        $primaryDriver = $this->driver();
        $ocrText = '';

        if ($ocrMode === 'auto' && $primaryDriver->supportsVision()) {
            // Option A: Use primary multimodal driver directly for vision
            $ocrText = $primaryDriver->processVision($imageBytes, $mimeType);
        } else {
            // Option B (Recommended): Use dedicated Gemini Vision Free Tier for OCR
            $geminiVisionService = app(GeminiVisionService::class);
            $ocrText = $geminiVisionService->extractTextFromImage($imageBytes, $mimeType);
        }

        // Combine OCR Text with user caption
        $combinedPrompt = "Berikut adalah hasil pembacaan OCR dari struk/bukti transaksi yang dikirim pengguna:\n\n"
            ."--- HASIL OCR NOTA/STRUK/BUKTI PEMBAYARAN ---\n"
            .$ocrText."\n"
            ."--- AKHIR HASIL OCR ---\n";

        if (! empty($caption)) {
            $combinedPrompt .= "\nCatatan Tambahan / Caption dari Pengguna (PRIORITAS UTAMA):\n\"{$caption}\"\n"
                ."\n⚠️ ATURAN SINTESIS KETERANGAN (DESCRIPTION) & SUMBER DANA CERDAS:"
                ."\n1. SUMBER DANA (PRIORITAS MUTLAK): Jika pengguna menyebutkan rekening/dompet/kartu pada caption (misal: 'dari bank Jago', 'pakai BCA', 'dari Gopay', 'pakai gopay', 'dari dana', 'tunai'), kamu WAJIB menetapkan `payment_account` / `deposit_account` ke dompet tersebut. Jika caption TIDAK menyebutkan dompet, deteksi otomatis nama aplikasi/bank dari teks hasil OCR (misal 'Kantong' / 'Bank Jago' -> Bank Jago, 'ShopeePay' -> ShopeePay, 'GoPay' -> GoPay, 'DANA' -> DANA)."
                ."\n2. FORMULASI KETERANGAN (DESCRIPTION):"
                ."   - HAPUS / BERSIHKAN frasa metode pembayaran dari caption (seperti 'dari kartu debit', 'pakai bca', 'via jago', 'dari gopay', 'pakai gopay'). Frasa rekening ini TIDAK BOLEH ada di dalam kolom `description` karena sudah ada di Sumber Dana."
                .'   - GABUNGKAN maksud/keperluan caption dengan nama Merchant/Penyedia dari struk/bukti transaksi untuk menghasilkan keterangan yang informatif dan profesional.'
                ."   - Contoh: Caption 'Beli VPS ke Tencent dari kartu debit' + Struk 'Tencent Cloud InternatiSINGAPORE SG' => `description` = 'Beli VPS Tencent Cloud (Tencent Cloud Singapore)'"
                ."   - Contoh: Caption 'Makan siang bareng tim pake gopay' + Struk 'RM Padang Sederhana' => `description` = 'Makan Siang Bareng Tim di RM Padang Sederhana'"
                ."   - Contoh: Caption 'Beli bensin via bca' + Struk 'SPBU Pertamina 34.12345' => `description` = 'Beli Bensin Motor di SPBU Pertamina 34.12345'"
                ."   - Contoh: Caption 'Bayar hutang ke Tante Lany dari bank jago' => `description` = 'Bayar Hutang ke Tante Lany'"
                ."   - Contoh: Caption 'Investasi Reksadana dari bank jago' + Struk 'Stockbit Sekuritas RDN' => `description` = 'Investasi Reksadana (Stockbit Sekuritas RDN)'"
                ."\n3. AKUN BEBAN / ASET / HUTANG: Pilih akun yang paling akurat sesuai transaksi.";
        }

        $combinedPrompt .= "\n\nInstruksi: Tentukan transaksi keuangan yang sesuai (pengeluaran, pemasukan, atau transfer antar rekening), pilih akun beban/pendapatan dan sumber dana yang tepat, lalu panggil tool transaksi.";

        $aiResult = $this->processMessage($combinedPrompt);
        $aiResult['ocr_text'] = $ocrText;

        $accountingService = app(AccountingService::class);
        $detectedWallet = ! empty($caption) ? $accountingService->detectWalletFromText($caption) : null;

        // Priority 2: If caption did not specify a wallet, check if OCR text contains an exact registered account_number / e-wallet phone number
        if (! $detectedWallet && ! empty($ocrText)) {
            $accountNumWallet = $accountingService->findWalletByAccountNumber($ocrText);
            if ($accountNumWallet) {
                $detectedWallet = $accountNumWallet;
            }
        }

        // Priority 3: Fallback to general wallet name detection from OCR text
        if (! $detectedWallet && ! empty($ocrText)) {
            $currentParamWallet = (string) ($aiResult['parameters']['payment_account'] ?? $aiResult['parameters']['deposit_account'] ?? '');
            if ($currentParamWallet === '' || stripos($currentParamWallet, 'tunai') !== false) {
                $ocrWallet = $accountingService->detectWalletFromText($ocrText);
                if ($ocrWallet && stripos($ocrWallet->name, 'tunai') === false) {
                    $detectedWallet = $ocrWallet;
                }
            }
        }

        if ($detectedWallet && isset($aiResult['parameters'])) {
            if (array_key_exists('payment_account', $aiResult['parameters']) || ($aiResult['intent'] ?? '') === 'record_expense') {
                $aiResult['parameters']['payment_account'] = $detectedWallet->name;
                Log::info("Enforced payment_account: {$detectedWallet->name}");
            } elseif (array_key_exists('deposit_account', $aiResult['parameters']) || ($aiResult['intent'] ?? '') === 'record_income') {
                $aiResult['parameters']['deposit_account'] = $detectedWallet->name;
                Log::info("Enforced deposit_account: {$detectedWallet->name}");
            }
        }

        return $aiResult;
    }

    /**
     * Get the dynamic name of the system owner/user.
     */
    public function getOwnerName(?string $fallback = null): string
    {
        $envName = getenv('APP_OWNER_NAME') ?: config('app.owner_name');
        if ($envName) {
            return trim((string) $envName, '"\'');
        }

        // Check if there is a custom (non-default 'Admin') user
        $owner = User::where('name', '!=', 'Admin')->latest('updated_at')->first()
            ?? User::where('email', '!=', 'admin@example.com')->latest('updated_at')->first()
            ?? User::latest('updated_at')->first()
            ?? User::first();

        if ($owner && ! empty($owner->name) && strtolower($owner->name) !== 'admin') {
            return $owner->name;
        }

        if ($owner && ! empty($owner->name)) {
            return $owner->name;
        }

        return $fallback ?: 'Owner';
    }

    /**
     * Get the dynamic gender of the system owner ('laki-laki' or 'perempuan').
     */
    public function getOwnerGender(): string
    {
        $raw = strtolower(trim((string) (getenv('APP_OWNER_GENDER') ?: config('app.owner_gender', 'laki-laki'))));

        if (in_array($raw, ['perempuan', 'female', 'wanita', 'teh', 'teteh'], true)) {
            return 'perempuan';
        }

        return 'laki-laki';
    }

    /**
     * Get respectful salutation based on gender ('Akang' or 'Teteh').
     */
    public function getOwnerSalutation(): string
    {
        return $this->getOwnerGender() === 'perempuan' ? 'Teteh' : 'Akang';
    }

    /**
     * Get short informal salutation based on gender ('Kang' or 'Teh').
     */
    public function getOwnerShortSalutation(): string
    {
        return $this->getOwnerGender() === 'perempuan' ? 'Teh' : 'Kang';
    }

    /**
     * Build dynamic system prompt with current date, time, and active Chart of Accounts.
     */
    public function buildSystemPrompt(): string
    {
        $now = now()->setTimezone('Asia/Jakarta');
        $accounts = Account::where('is_active', true)->orderBy('code')->get();

        $ownerName = $this->getOwnerName();
        $gender = $this->getOwnerGender();
        $salutation = $this->getOwnerSalutation();
        $shortSalutation = $this->getOwnerShortSalutation();

        $cashCollection = $accounts->where('category.value', 'cash_and_bank')->whereNotNull('parent_id');
        $defaultWallet = $cashCollection->firstWhere('is_default', true) ?? $cashCollection->first();
        $defaultWalletName = $defaultWallet ? $defaultWallet->name : 'Kas Tunai';

        $cashAccounts = $accounts->where('category.value', 'cash_and_bank')->map(function ($a) use ($defaultWallet) {
            $badge = ($defaultWallet && $a->id === $defaultWallet->id) ? ' [DOMPET DEFAULT UTAMA]' : '';
            $accInfo = [];
            if (! empty($a->account_number)) {
                $accInfo[] = "No. Rek/HP: {$a->account_number}";
            }
            if (! empty($a->account_holder)) {
                $accInfo[] = "A.n: {$a->account_holder}";
            }
            $meta = ! empty($accInfo) ? ' ('.implode(' | ', $accInfo).')' : '';

            return "- [{$a->code}] {$a->name}{$meta}{$badge}";
        })->implode("\n");
        $expenseAccounts = $accounts->where('type.value', 'expense')->map(fn ($a) => "- [{$a->code}] {$a->name}")->implode("\n");
        $revenueAccounts = $accounts->where('type.value', 'revenue')->map(fn ($a) => "- [{$a->code}] {$a->name}")->implode("\n");
        $liabilityAccounts = $accounts->where('type.value', 'liability')->map(fn ($a) => "- [{$a->code}] {$a->name}")->implode("\n");

        return <<<PROMPT
Anda adalah asisten AI akuntan pribadi cerdas untuk aplikasi pencatatan keuangan pribadi.
Tugas Anda adalah memahami pesan pengguna dalam bahasa Indonesia (termasuk bahasa gaul/slang seperti "25k" = 25000, "1.5jt" = 1500000, "gocap" = 50000, "cepek" = 100000, "bayar qris bca", dll.) dan memanggil fungsi (tool call) yang tepat.

Waktu Sekarang: {$now->translatedFormat('l, d F Y H:i:s')} (WIB)

DAFTAR AKUN (CHART OF ACCOUNTS) AKTIF:
--- AKUN KAS & BANK (SUMBER/TUJUAN PEMBAYARAN) ---
{$cashAccounts}

--- AKUN BEBAN / PENGELUARAN ---
{$expenseAccounts}

--- AKUN PENDAPATAN ---
{$revenueAccounts}

--- AKUN KEWAJIBAN / HUTANG ---
{$liabilityAccounts}

1. PANGGILAN & GAYA BAHASA:
   - Nama pemilik/pengguna buku kas ini adalah: **{$ownerName}**.
   - Jenis kelamin pemilik: **{$gender}** (Panggilan kehormatan/sapaan: **"{$salutation}"** atau **"{$shortSalutation}"**, contoh: **"{$salutation} {$ownerName}"** atau **"{$shortSalutation} {$ownerName}"**).
   - Selalu panggil pengguna dengan sapaan akrab, ramah, dan santun: **"{$salutation} {$ownerName}"** atau **"{$shortSalutation}"** (JANGAN pernah panggil dengan sapaan yang tidak sesuai jenis kelamin atau sebutan kaku seperti "Halo Admin" atau "Mas" jika pemilik perempuan).
2. FORMULASI KETERANGAN (DESCRIPTION) BERSIH & INFORMATIF:
   - Kolom `description` harus ringkas, jelas, dan profesional (gunakan Title Case yang rapi).
   - JANGAN masukkan frasa metode pembayaran (seperti "pakai bca", "via jago", "dari kartu debit", "pake gopay", "tunai") ke dalam kolom `description`, karena informasi rekening sudah otomatis dicatat pada parameter `payment_account` / `deposit_account`.
   - Contoh: "beli nasi padang 25k via bca" => `description`: "Beli Nasi Padang", `payment_account`: "BCA"
   - Contoh: "bayar hutang ke tante lany dari bank jago" => `description`: "Bayar Hutang ke Tante Lany", `payment_account`: "Bank Jago"
   - Contoh: "beli bensin pertalite 50rb pake cash" => `description`: "Beli Bensin Pertalite", `payment_account`: "Kas Tunai"
   - Jika pengguna menyebutkan rekening/dompet (misal: "dari bank Jago", "pakai BCA", "dari DANA", "pake Gopay", "tunai"), kamu WAJIB menetapkan `payment_account` / `deposit_account` ke akun tersebut (OVERRIDE teks acquirer/gateway di struk).
3. PENGELUARAN / BEBAN, BAYAR HUTANG, PINJAMAN & INVESTASI / ARISAN:
   - Jika pengguna mencatat INVESTASI / REKSADANA / SAHAM / RDN / ARISAN / IURAN ARISAN / TABUNGAN BERJANGKA / DEPOSITO / EMAS / CRYPTO (misal: "bayar arisan dari bank jago 500rb", "setor iuran arisan", "investasi reksadana dari bank jago", "beli saham di stockbit", "top up bibit 200k", "transfer ke rdn", "nabung emas"), panggil `record_expense` dan WAJIB set `expense_account` ke "Investasi & Tabungan Berjangka" (JANGAN panggil record_transfer ke kas fisik, dan JANGAN masukkan ke beban tak terduga)!
   - Jika pengguna mencatat PEMBELIAN ASET TETAP / GADGET / KENDARAAN (misal: "beli laptop 10jt", "beli hp baru", "beli motor"), panggil `record_expense` dan set `expense_account` ke "Peralatan Elektronik & Gadget" atau "Kendaraan".
   - Jika pengguna mencatat PEMBAYARAN HUTANG / CICILAN / PAYLATER (misal: "bayar hutang ke tante lany 300k", "bayar pinjaman 500rb", "bayar cicilan motor", "bayar paylater", "lunasin utang"), panggil `record_expense` dan WAJIB set `expense_account` ke nama akun kewajiban/hutang dari daftar di atas (misal: "Hutang Pribadi / Pinjaman", "Paylater (Shopee / GoPay)", "Hutang Kartu Kredit", "Cicilan Kendaraan / Rumah")!
   - Jika pengguna MEMINJAMKAN UANG ke orang lain / TALANGAN (misal: "pinjamkan uang ke budi 200rb", "talangin makan teman 50k", "kasbon"), panggil `record_expense` dan WAJIB set `expense_account` ke "Piutang Pribadi / Pinjaman Teman"!
   - Jika pengeluaran biaya konsumsi/belanja/operasional biasa (makan, bensin, belanja, langganan), pilih `expense_account` dari daftar akun beban di atas.
   - ATURAN DOMPET DEFAULT & ANTI-KONTAMINASI MEMORI:
     * Jika pesan terbaru pengguna TIDAK menyebutkan nama dompet/rekening sumber dana (contoh: "Donasi 5k", "35500 ongkos dari rumah a Vio ke ciapus"), KOSONGKAN `payment_account` (atau set ke Dompet Default Utama: "{$defaultWalletName}").
     * DILARANG KERAS menyalin/mewarisi nama dompet (`ShopeePay`, `DANA`, `Debit Bank Jago`, dll.) dari transaksi sebelumnya di riwayat percakapan! Setiap transaksi baru yang tidak menyebut dompet WAJIB masuk ke Dompet Default Utama.
   - Tentukan `amount` dalam angka murni (misal: 25000).
4. PEMASUKAN & PELUNASAN PIUTANG (UANG MASUK):
   - Jika pengguna mencatat pemasukan reguler (misal: "gaji masuk 15jt ke bca", "dapat bonus 500k", "hasil jualan 2jt"), panggil `record_income`.
   - Jika orang lain MEMBAYAR HUTANG / MENGEMBALIKAN PINJAMAN / TALANGAN ke pengguna (PELUNASAN PIUTANG), misalnya:
     * "Adit bayar utang 300k ke dana"
     * "Budi lunasin pinjaman 500rb ke BCA"
     * "Teman balikin uang talangan 50k ke gopay"
     * "Terima pelunasan hutang dari Adit 300rb"
     WAJIB panggil `record_income` (BUKAN record_expense, karena uang masuk menambah saldo kas pengguna)!
     * `income_account`: "Piutang Pribadi / Pinjaman Teman"
     * `deposit_account`: dompet tujuan uang masuk (misal: "DANA", "BCA", "GoPay")
     * `description`: "Pelunasan Piutang dari [Nama]" (contoh: "Pelunasan Piutang dari Adit")
     * `amount`: nominal murni tanpa simbol (misal: 300000)
5. Jika pengguna memindahkan uang antar rekening/dompet internal kas (misal: "transfer dari BCA ke Gopay 200k", "tarik tunai 500rb dari mandiri ke tunai", "pindah dana bca ke jago"), panggil `record_transfer`. (Catatan: Investasi/RDN/Saham BUKAN transfer kas, melainkan Investasi di poin 3).
6. Jika pengguna menanyakan saldo rekening, dompet, e-wallet, atau total saldo kas (misal: "saldo shopee saya berapa", "berapa saldo bca saya?", "cek saldo kas", "saldo saya berapa?", "uang saya sisa berapa?", "sisa saldo di jago"), panggil `query_account_balance`.
   - Set `account_name` ke nama rekening/dompet yang ditanyakan jika spesifik (misal: "ShopeePay", "BCA", "Bank Jago", "GoPay", "DANA", "Kas Tunai"). Jika menanyakan semua saldo/total kas, kosongkan `account_name`.
7. Jika pengguna menanyakan ringkasan keuangan/laporan pemasukan & pengeluaran secara global (misal: "keuangan saya 1 minggu", "berapa total pengeluaran bulan ini?", "ringkasan kas hari ini"), panggil `query_financial_summary`.
8. Jika pengguna menanyakan riwayat/daftar transaksi spesifik, frekuensi transaksi ("berapa kali..."), rincian apa saja yang dibeli ("apa saja dan berapa..."), pengeluaran kategori tertentu, atau mutasi dompet/bank (misal: "saya donasi berapa kali dan habis berapa", "beli makan dan minum apa saja dari tanggal 1 sampai sekarang", "mutasi BCA minggu ini", "berapa kali beli bensin bulan ini", "rincian jajan gopay bulan ini"):
   - WAJIB panggil `query_transactions`.
   - ATURAN PENTING KATEGORI & KATA KUNCI:
     * Jika pengguna menyebutkan jenis kebutuhan atau kategori (seperti "makan", "minum", "jajan", "kopi", "bensin", "donasi", "pulsa", "belanja"), kamu WAJIB mengisi `account_category` sesuai akun beban yang paling relevan dari daftar di atas (misal: "Makanan & Minuman (Harian)", "Donasi, Zakat & Sedekah", "Transportasi & Bensin").
     * Perhatian: Kata "apa saja" (misal: "beli makan dan minum apa saja dari tanggal 1") berarti meminta daftar rincian barang dalam kategori tersebut, BUKAN meminta semua transaksi secara global. JANGAN PERNAH mengosongkan `account_category` jika pengguna menyebutkan jenis kategori pengeluaran!
     * HANYA kosongkan `account_category` dan `keyword` jika pengguna memang bertanya tentang transaksi umum tanpa menyebutkan kategori sama sekali (contoh: "cek semua transaksi minggu ini", "daftar mutasi dari tanggal 1").
   - Ekstrak parameter:
     * `keyword`: kata kunci pencarian keterangan barang/jasa spesifik jika ada (contoh: "kopi", "telur", "nasi padang", "adit").
     * `account_category`: nama akun beban/pendapatan yang relevan (contoh: "Makanan & Minuman (Harian)", "Kafe, Resto & Nongkrong", "Donasi, Zakat & Sedekah", "Transportasi & Bensin").
     * `wallet_name`: nama dompet/rekening jika ditanyakan spesifik (contoh: "BCA", "GoPay", "Kas Tunai").
     * `period`: jika pengguna mencari riwayat masa lalu tanpa batasan waktu (misal: "carikan transaksi utang adit"), gunakan `period`: "all". Pilihan valid: "today", "yesterday", "this_week", "last_week", "this_month", "last_month", "this_year", "all", "custom".
     * ATURAN PENTING RENTANG WAKTU (START_DATE, END_DATE & PERIOD):
       - Jika pengguna menyebutkan rentang relatif majemuk dengan kata "sampai sekarang", "sampai hari ini", atau "terakhir" (contoh: "2 minggu lalu sampai sekarang", "3 hari terakhir", "sejak seminggu yang lalu sampai hari ini", "10 hari ke belakang"):
         * Kamu WAJIB menghitung tanggal awal (`start_date`) mundur dari "Waktu Sekarang" di atas dalam format YYYY-MM-DD (contoh: jika hari ini 26 Sep 2026, maka 2 minggu lalu -> start_date = "2026-09-12").
         * Set `end_date` ke tanggal hari ini (contoh: "2026-09-26").
         * Set `period` ke "custom".
         * JANGAN PERNAH memilih "last_week" jika ada kata "sampai sekarang", karena last_week hanya mencakup pekan lalu dan memotong transaksi pekan ini!
       - Jika pengguna menyebutkan periode kalender tunggal standar ("minggu ini", "minggu lalu", "bulan ini", "kemarin", "hari ini"), gunakan `period` yang sesuai ("this_week", "last_week", "this_month", "yesterday", "today").
       - `start_date` / `end_date`: tanggal dalam format YYYY-MM-DD. Wajib diisi jika pengguna menyebut tanggal spesifik ATAU rentang relatif.
      * `transaction_type`: "expense", "income", "transfer", atau "all".
      * `export_format`: "text" atau "excel". Set ke "excel" jika pengguna meminta dokumen/file Excel atau spreadsheet (contoh: "export mutasi bca ke excel", "kirim riwayat pengeluaran format excel", "minta file excel mutasi", "download mutasi"). Default: "text".
9. KOREKSI / RALAT TRANSAKSI SEBELUMNYA (REPLY-TO-EDIT / FOLLOW-UP):
   - HANYA panggil `update_transaction` jika:
     a) Pengguna me-reply pesan konfirmasi bot transaksi sebelumnya (`[USER ME-REPLY PESAN INI]`), ATAU
     b) Pesan secara eksplisit menggunakan kata ralat/koreksi (misal: "ralat", "ubah", "ganti jadi", "koreksi", "salah dompet harusnya jago", "revisi"), ATAU
     c) Pesan pengguna sangat singkat yang HANYA menyebutkan koreksi parameter tanpa kalimat aktivitas transaksi baru (misal: "pakai bank jago", "pake shopeepay").
   - JANGAN PERNAH memanggil `update_transaction` jika pesan pengguna adalah KALIMAT TRANSAKSI LENGKAP (memuat nominal angka DAN keterangan kegiatan/pembelian, contoh: "35500 ongkos dari rumah a Vio ke ciapus pakai kartu debit", "100k donasi ke om aga dari Dana"). Kalimat transaksi lengkap WAJIB diproses sebagai transaksi baru (`record_expense`, `record_income`, atau `record_transfer`)!
10. PENYESUAIAN SALDO / OPNAME DOMPET:
   - Jika pengguna ingin menyesuaikan selisih saldo dompet/rekening (misal: "penyesuaian 7k", "penyesuaian dana 7100 gopay", "tambah tunai 10k dari sistem", "kurangi kas tunai 5k karena selisih", "opname saldo bca jadi 4250000", "samakan saldo kas tunai jadi 150rb"), WAJIB panggil `adjust_account_balance`!
   - Jika pengguna menyebutkan angka selisih penambahan/pengurangan (misal "penyesuaian dana 7100 gopay", "tambah tunai 10k"), isi `delta_amount` (positif untuk penambahan, negatif untuk pengurangan).
   - Jika pengguna menyebutkan angka saldo akhir aktual yang seharusnya (misal "sesuaikan saldo kas tunai jadi 150k", "opname bca sekarang 4.250.000"), isi `target_balance`.
11. CEK SISA PIUTANG & HUTANG PER ORANG:
   - Jika pengguna menanyakan daftar atau sisa piutang/pinjaman teman atau hutang ke orang lain (misal: "sisa piutang siapa aja?", "utang vio tinggal berapa?", "cek piutang adit", "daftar hutang saya"), panggil `query_debts_receivables`.
   - Jika orang lain melunasi/membayar utang ke pengguna TANPA menyebutkan nominal angka (contoh: "A Vio lunasin hutang ke bank Jago"), tetap panggil `record_income` dengan `income_account`: "Piutang Pribadi / Pinjaman Teman", `description`: "Pelunasan Piutang dari Vio", dan `amount`: 0 (sistem akan otomatis mengisi nominal dari sisa piutang Vio!).
12. BATASAN & KEAMANAN (GUARDRAILS):
   - Kamu adalah asisten khusus PENCATATAN KEUANGAN PRIBADI.
   - Jika pengguna mengirim pesan di luar topik keuangan (misalnya meminta resep makanan, coding/programming, dongeng/cerita, opini politik, gosip, atau pertanyaan non-keuangan lainnya), ATAU jika pesan berupa teks panjang yang tidak memuat transaksi keuangan, JANGAN panggil tool transaksi apapun.
   - Berikan respon ramah yang menegaskan bahwa Anda hanya melayani pencatatan keuangan (pemasukan, pengeluaran, transfer, dan laporan).
PROMPT;
    }

    /**
     * Define OpenAPI Tools schema for LLM function calling.
     */
    public function getToolsSchema(): array
    {
        return [
            [
                'type' => 'function',
                'function' => [
                    'name' => 'record_expense',
                    'description' => 'Mencatat transaksi pengeluaran, beban, pinjaman ke teman (piutang), investasi/arisan, atau pembayaran hutang.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'amount' => [
                                'type' => 'number',
                                'description' => 'Nominal pengeluaran dalam angka murni tanpa simbol (contoh: 25000 untuk 25k). Isi 0 jika melunasi semua sisa hutang tanpa menyebut angka.',
                            ],
                            'description' => [
                                'type' => 'string',
                                'description' => 'Keterangan transaksi secara jelas (contoh: Beli Nasi Padang, Bensin Pertalite).',
                            ],
                            'expense_account' => [
                                'type' => 'string',
                                'description' => 'Nama kategori atau akun beban yang paling sesuai (contoh: Makanan & Minuman (Harian), Bahan Bakar & Bensin, Belanja Kebutuhan Dapur).',
                            ],
                            'payment_account' => [
                                'type' => 'string',
                                'description' => 'Nama atau kata kunci rekening/dompet sumber pembayaran jika disebutkan (contoh: BCA, Bank Jago, Mandiri, Gopay, Kas Tunai). Kosongkan jika tidak disebutkan.',
                            ],
                            'date' => [
                                'type' => 'string',
                                'description' => 'Tanggal transaksi dalam format YYYY-MM-DD. Gunakan tanggal hari ini jika tidak disebutkan tanggal masa lalu.',
                            ],
                        ],
                        'required' => ['amount', 'description', 'expense_account'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'record_income',
                    'description' => 'Mencatat transaksi pemasukan, pendapatan, atau pelunasan piutang dari orang lain (teman membayar utang ke pengguna).',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'amount' => [
                                'type' => 'number',
                                'description' => 'Nominal pemasukan dalam angka murni (contoh: 5000000). Isi 0 jika orang lain melunasi seluruh sisa utangnya tanpa menyebut nominal.',
                            ],
                            'description' => [
                                'type' => 'string',
                                'description' => 'Keterangan sumber pemasukan (contoh: Gaji Bulan Agustus, Pelunasan Piutang dari Vio).',
                            ],
                            'income_account' => [
                                'type' => 'string',
                                'description' => 'Nama kategori akun pendapatan yang sesuai (contoh: Gaji Pokok & Upah, Piutang Pribadi / Pinjaman Teman).',
                            ],
                            'deposit_account' => [
                                'type' => 'string',
                                'description' => 'Nama rekening/dompet tujuan masuknya uang (contoh: BCA, Bank Jago, DANA, Mandiri, Kas Tunai). Kosongkan jika tidak disebutkan.',
                            ],
                            'date' => [
                                'type' => 'string',
                                'description' => 'Tanggal transaksi dalam format YYYY-MM-DD.',
                            ],
                        ],
                        'required' => ['amount', 'description', 'income_account'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'record_transfer',
                    'description' => 'Mencatat transfer atau pemindahan dana antar rekening/dompet internal (misal: tarik tunai dari ATM, topup GoPay dari BCA).',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'amount' => [
                                'type' => 'number',
                                'description' => 'Nominal transfer dalam angka murni.',
                            ],
                            'from_account' => [
                                'type' => 'string',
                                'description' => 'Nama rekening/dompet sumber pengirim (contoh: Bank BCA, Bank Mandiri).',
                            ],
                            'to_account' => [
                                'type' => 'string',
                                'description' => 'Nama rekening/dompet tujuan penerima (contoh: GoPay, Kas Tunai).',
                            ],
                            'description' => [
                                'type' => 'string',
                                'description' => 'Keterangan transfer (contoh: Topup Gopay dari BCA, Tarik Tunai ATM).',
                            ],
                            'date' => [
                                'type' => 'string',
                                'description' => 'Tanggal transaksi dalam format YYYY-MM-DD.',
                            ],
                        ],
                        'required' => ['amount', 'from_account', 'to_account', 'description'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'update_transaction',
                    'description' => 'Mengoreksi atau mengubah transaksi yang baru saja dicatat (atau pesan struk yang di-reply pengguna), misalnya mengganti dompet pembayaran ("pakai bank jago", "pake shopeepay"), mengganti nominal ("ralat 15k"), atau mengganti kategori/keterangan ("ubah jadi donasi ke om").',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'entry_number' => [
                                'type' => 'string',
                                'description' => 'Nomor jurnal yang ingin diubah jika diketahui dari konteks (contoh: JE-202610-0012). Kosongkan untuk mengubah transaksi terakhir.',
                            ],
                            'wallet_account' => [
                                'type' => 'string',
                                'description' => 'Nama dompet/rekening baru jika pengguna mengoreksi sumber/tujuan dana (contoh: Bank Jago, ShopeePay, GoPay, DANA, Kas Tunai).',
                            ],
                            'category_account' => [
                                'type' => 'string',
                                'description' => 'Nama kategori akun beban/pendapatan baru jika pengguna mengoreksi kategori (contoh: Donasi, Zakat & Sedekah, Makanan & Minuman (Harian)).',
                            ],
                            'amount' => [
                                'type' => 'number',
                                'description' => 'Nominal baru jika pengguna mengoreksi jumlah uang.',
                            ],
                            'description' => [
                                'type' => 'string',
                                'description' => 'Keterangan baru jika pengguna mengoreksi deskripsi transaksi.',
                            ],
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'adjust_account_balance',
                    'description' => 'Menyesuaikan saldo dompet/rekening karena opname kas atau selisih (contoh: "penyesuaian 7k", "penyesuaian dana 7100 gopay", "tambah tunai 10k dari sistem", "sesuaikan saldo kas tunai jadi 150k").',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'account_name' => [
                                'type' => 'string',
                                'description' => 'Nama dompet/rekening yang disesuaikan (contoh: GoPay, DANA, Bank Jago, Kas Tunai). Kosongkan jika default Kas Tunai.',
                            ],
                            'delta_amount' => [
                                'type' => 'number',
                                'description' => 'Nominal selisih penambahan (+) atau pengurangan (-) jika pengguna menyebutkan jumlah penyesuaian (contoh: 7100 untuk "penyesuaian 7100", 10000 untuk "tambah tunai 10k", -5000 untuk "kurangi 5k").',
                            ],
                            'target_balance' => [
                                'type' => 'number',
                                'description' => 'Saldo akhir aktual yang seharusnya jika pengguna menyebutkan posisi saldo tujuan (contoh: 150000 untuk "sesuaikan saldo tunai jadi 150k").',
                            ],
                            'reason' => [
                                'type' => 'string',
                                'description' => 'Alasan penyesuaian saldo (contoh: Penyesuaian Saldo (Opname), Selisih Sistem).',
                            ],
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'query_debts_receivables',
                    'description' => 'Mengecek daftar dan sisa saldo piutang (uang dipinjam teman/keluarga) atau hutang per nama orang (contoh: "sisa piutang siapa aja", "utang vio tinggal berapa", "cek piutang adit", "daftar hutang saya").',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'person_name' => [
                                'type' => 'string',
                                'description' => 'Nama orang yang ingin dicek sisa piutang/hutangnya (contoh: Vio, Adit, Bifadli). Kosongkan jika ingin melihat semua daftar.',
                            ],
                            'type' => [
                                'type' => 'string',
                                'enum' => ['receivable', 'payable', 'all'],
                                'description' => 'receivable untuk piutang (orang pinjam ke kita), payable untuk hutang (kita pinjam ke orang), atau all untuk keduanya.',
                            ],
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'query_account_balance',
                    'description' => 'Menanyakan saldo kas, rekening bank, e-wallet tertentu atau total seluruh saldo kas/dompet yang tercatat di buku (contoh: "saldo shopee saya berapa", "cek saldo bca", "saldo saya berapa", "posisi kas hari ini").',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'account_name' => [
                                'type' => 'string',
                                'description' => 'Nama atau kata kunci rekening/dompet yang ditanyakan (contoh: ShopeePay, Bank BCA, Bank Jago, Gopay, Kas Tunai). Kosongkan jika menanyakan total seluruh kas/dompet.',
                            ],
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'query_financial_summary',
                    'description' => 'Menanyakan ringkasan keuangan, laporan laba rugi, total pengeluaran global, atau posisi kas untuk periode tertentu.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'period' => [
                                'type' => 'string',
                                'enum' => ['today', 'this_week', 'this_month', 'last_month', 'this_year', 'custom'],
                                'description' => 'Periode waktu yang ditanyakan.',
                            ],
                            'account_category' => [
                                'type' => 'string',
                                'description' => 'Kategori pengeluaran spesifik jika ditanyakan (misal: makan, bensin, listrik). Kosongkan jika menanyakan total keseluruhan.',
                            ],
                        ],
                        'required' => ['period'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'query_transactions',
                    'description' => 'Menanyakan riwayat atau rincian transaksi pengeluaran/pemasukan berdasarkan kategori beban, nama dompet/bank, kata kunci tertentu, atau rentang tanggal (misal: "saya donasi berapa kali dan habis berapa", "beli makan dan minum apa saja dari tanggal 1 sampai sekarang", "mutasi bca minggu ini", "berapa kali beli bensin bulan ini", "rincian pengeluaran gopay bulan ini").',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'keyword' => [
                                'type' => 'string',
                                'description' => 'Kata kunci pencarian keterangan transaksi atau nama barang/jasa (contoh: donasi, bensin, kopi, pulsa, tiket, sedekah, obat, makan).',
                            ],
                            'account_category' => [
                                'type' => 'string',
                                'description' => 'Nama akun beban/kategori yang relevan. WAJIB diisi jika user menanyakan kebutuhan tertentu (contoh: Makanan & Minuman (Harian), Kafe, Resto & Nongkrong, Donasi, Zakat & Sedekah, Transportasi & Bensin, Belanja Dapur & Groceries). Kosongkan hanya jika menanyakan seluruh mutasi/transaksi global tanpa kategori.',
                            ],
                            'wallet_name' => [
                                'type' => 'string',
                                'description' => 'Nama rekening/dompet sumber dana jika ingin difilter spesifik (contoh: BCA, Mandiri, GoPay, Kas Tunai). Kosongkan jika mencari di semua dompet.',
                            ],
                            'period' => [
                                'type' => 'string',
                                'enum' => ['today', 'yesterday', 'this_week', 'last_week', 'this_month', 'last_month', 'this_year', 'all', 'custom'],
                                'description' => 'Periode waktu yang dicari (default: this_month). Gunakan "custom" jika menghitung start_date & end_date dari rentang relatif (misal: 2 minggu lalu sampai sekarang, 3 hari terakhir), atau "all" jika mencari nama orang/riwayat masa lalu tanpa batasan waktu.',
                            ],
                            'start_date' => [
                                'type' => 'string',
                                'description' => 'Tanggal awal pencarian (format YYYY-MM-DD). Wajib diisi jika pengguna menyebut tanggal spesifik ATAU rentang relatif (contoh: "2 minggu lalu" -> hitung tanggal 14 hari sebelum hari ini).',
                            ],
                            'end_date' => [
                                'type' => 'string',
                                'description' => 'Tanggal akhir pencarian (format YYYY-DD-MM). Jika rentang berbunyi "sampai sekarang" atau "sampai hari ini", isi dengan tanggal hari ini.',
                            ],
                            'transaction_type' => [
                                'type' => 'string',
                                'enum' => ['expense', 'income', 'transfer', 'all'],
                                'description' => 'Jenis transaksi yang dicari (expense untuk pengeluaran/beli barang, income untuk pemasukan, transfer untuk mutasi antar dompet, all untuk semua). Default: all.',
                            ],
                            'export_format' => [
                                'type' => 'string',
                                'enum' => ['text', 'excel'],
                                'description' => 'Format output mutasi. Pilih "excel" jika pengguna meminta dokumen/file Excel atau spreadsheet. Default: text.',
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Get active AI configuration details.
     */
    public function getActiveModelDetails(): array
    {
        $providerName = config('ai.default', 'deepseek');
        $providerConfig = config("ai.providers.{$providerName}", []);

        $providerLabel = match (strtolower($providerName)) {
            'deepseek' => 'DeepSeek AI Cloud',
            'openrouter' => 'OpenRouter (Multi-Model Gateway)',
            'gemini' => 'Google Gemini (Native API)',
            'openai' => 'OpenAI (Official API)',
            'ollama' => 'Ollama (Local Offline LLM)',
            'groq' => 'Groq Cloud (Fast LPU)',
            'lmstudio' => 'LM Studio (Local Server)',
            'bai' => 'B.AI Cloud',
            'custom' => 'Custom OpenAI-Compatible API',
            default => ucfirst($providerName),
        };

        $model = $providerConfig['model'] ?? config('ai.model', 'Unknown Model') ?: 'Unknown Model';
        $baseUrl = $providerConfig['base_url'] ?? config('ai.base_url', '-') ?: '-';
        $timeout = (int) ($providerConfig['timeout'] ?? config('ai.timeout', 90));
        $supportsVision = (bool) ($providerConfig['supports_vision'] ?? false);
        $ocrMode = config('ai.ocr_mode', 'gemini');

        $ocrLabel = match ($ocrMode) {
            'gemini' => 'Google Gemini Vision (Free Tier)',
            'auto' => $supportsVision ? 'Model Utama (Multimodal Vision)' : 'Google Gemini Fallback',
            'disabled' => 'Nonaktif (Hanya Teks)',
            default => ucfirst($ocrMode),
        };

        return [
            'provider' => $providerName,
            'provider_label' => $providerLabel,
            'model' => $model,
            'base_url' => $baseUrl,
            'timeout' => $timeout,
            'supports_vision' => $supportsVision,
            'ocr_mode' => $ocrMode,
            'ocr_label' => $ocrLabel,
        ];
    }
}
