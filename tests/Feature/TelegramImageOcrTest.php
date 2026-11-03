<?php

use App\Enums\AccountCategory;
use App\Enums\AccountType;
use App\Enums\TelegramMessageStatus;
use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\TelegramMessage;
use App\Services\Accounting\AccountingService;
use App\Services\Ai\AiServiceManager;
use App\Services\Telegram\TelegramBotService;
use Database\Seeders\AccountSeeder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('public');
    $this->seed(AccountSeeder::class);
    $parent = Account::where('code', '1-10000')->first();
    Account::firstOrCreate(['code' => '1-10001'], [
        'name' => 'Kas Tunai (Dompet Fisik)',
        'type' => AccountType::Asset,
        'category' => AccountCategory::CashAndBank,
        'parent_id' => $parent?->id,
        'is_active' => true,
        'is_default' => true,
    ]);
    Account::firstOrCreate(['code' => '1-10002'], [
        'name' => 'Bank BCA',
        'type' => AccountType::Asset,
        'category' => AccountCategory::CashAndBank,
        'parent_id' => $parent?->id,
        'is_active' => true,
    ]);

    Config::set('telegram.allowed_user_ids', ['123456789']);
    Config::set('telegram.bot_token', 'mock_bot_token');
});

test('bot processes photo receipt via Gemini OCR and AI accounting pipeline', function () {
    // Generate a valid 100x100 dummy JPEG binary
    $img = imagecreatetruecolor(100, 100);
    ob_start();
    imagejpeg($img);
    $validImageBytes = ob_get_clean();
    imagedestroy($img);

    // 1. Fake Telegram HTTP endpoints (getFile, download file, sendMessage)
    Http::fake([
        'https://api.telegram.org/botmock_bot_token/getFile' => Http::response([
            'ok' => true,
            'result' => [
                'file_id' => 'photo_12345',
                'file_path' => 'photos/file_99.jpg',
            ],
        ], 200),
        'https://api.telegram.org/file/botmock_bot_token/photos/file_99.jpg' => Http::response($validImageBytes, 200),
        'https://api.telegram.org/botmock_bot_token/sendMessage' => Http::response(['ok' => true, 'result' => []], 200),
    ]);

    // 2. Mock AiServiceManager
    $mockAi = mock(AiServiceManager::class);
    $mockAi->shouldReceive('processReceiptImage')
        ->once()
        ->with($validImageBytes, 'image/jpeg', 'struk belanja dapur tadi siang')
        ->andReturn([
            'intent' => 'record_expense',
            'parameters' => [
                'amount' => 43000,
                'description' => 'Belanja Alfamart (Indomie & Telur)',
                'expense_account' => 'Belanja Dapur & Groceries',
                'payment_account' => 'Bank BCA',
                'date' => '2026-08-26',
            ],
            'ocr_text' => "ALFAMART KEBON JERUK\nTotal: Rp 43.000",
            'reply_text' => null,
        ]);

    $this->app->instance(AiServiceManager::class, $mockAi);

    $botService = app(TelegramBotService::class);

    // 4. Send Telegram update with photo
    $botService->handleUpdate([
        'message' => [
            'message_id' => 555,
            'chat' => ['id' => 123456789],
            'from' => ['id' => 123456789, 'username' => 'testuser'],
            'caption' => 'struk belanja dapur tadi siang',
            'photo' => [
                ['file_id' => 'thumb_1', 'width' => 100, 'height' => 100],
                ['file_id' => 'photo_12345', 'width' => 800, 'height' => 1200], // highest resolution
            ],
        ],
    ]);

    // 5. Assertions
    expect(JournalEntry::count())->toBe(1);
    $entry = JournalEntry::first();
    expect($entry->isBalanced())->toBeTrue()
        ->and($entry->total_debit)->toBe(43000.0)
        ->and($entry->description)->toBe('Belanja Alfamart (Indomie & Telur)')
        ->and($entry->receipt_image)->not->toBeNull()
        ->and($entry->receipt_image)->toStartWith('receipts/');

    $log = TelegramMessage::first();
    expect($log->status)->toBe(TelegramMessageStatus::Processed)
        ->and($log->receipt_image)->toBe($entry->receipt_image);

    // Assert message sent with receipt confirmation
    Http::assertSent(function ($request) {
        return str_contains($request->url(), 'sendMessage') &&
            str_contains($request['text'], 'NOTA / STRUK BERHASIL DIPROSES') &&
            str_contains($request['text'], 'Belanja Alfamart');
    });
});

test('caption payment method strictly overrides receipt image payment method and AI defaults', function () {
    $parent = Account::where('code', '1-10000')->first();
    $gopay = Account::firstOrCreate(['code' => '1-10003'], [
        'name' => 'E-Wallet GoPay',
        'type' => AccountType::Asset,
        'category' => AccountCategory::CashAndBank,
        'parent_id' => $parent?->id,
        'is_active' => true,
    ]);

    $img = imagecreatetruecolor(100, 100);
    ob_start();
    imagejpeg($img);
    $validImageBytes = ob_get_clean();
    imagedestroy($img);

    Http::fake([
        'https://api.telegram.org/botmock_bot_token/getFile' => Http::response([
            'ok' => true,
            'result' => [
                'file_id' => 'photo_padang',
                'file_path' => 'photos/file_padang.jpg',
            ],
        ], 200),
        'https://api.telegram.org/file/botmock_bot_token/photos/file_padang.jpg' => Http::response($validImageBytes, 200),
        'https://api.telegram.org/botmock_bot_token/sendMessage' => Http::response(['ok' => true, 'result' => []], 200),
    ]);

    // Simulate AI returning Kas Tunai because receipt OCR says Tabungan by Jago
    $mockAi = mock(AiServiceManager::class);
    $mockAi->shouldReceive('processReceiptImage')
        ->once()
        ->with($validImageBytes, 'image/jpeg', 'beli nasi Padang pakai gopay')
        ->andReturn([
            'intent' => 'record_expense',
            'parameters' => [
                'amount' => 18000,
                'description' => 'Beli Nasi Padang di Naufal Dimensi Software',
                'expense_account' => 'Makanan & Minuman (Harian)',
                'payment_account' => 'Kas Tunai', // AI mistakenly defaulted to Kas Tunai
                'date' => '2026-09-09',
            ],
            'ocr_text' => "Naufal Dimensi Software\nMetode pembayaran: Tabungan by Jago\nJumlah: Rp 18.000",
            'reply_text' => null,
        ]);

    $this->app->instance(AiServiceManager::class, $mockAi);

    $botService = app(TelegramBotService::class);

    $botService->handleUpdate([
        'message' => [
            'message_id' => 777,
            'chat' => ['id' => 123456789],
            'from' => ['id' => 123456789, 'username' => 'testuser'],
            'caption' => 'beli nasi Padang pakai gopay',
            'photo' => [
                ['file_id' => 'photo_padang', 'width' => 800, 'height' => 1200],
            ],
        ],
    ]);

    expect(JournalEntry::count())->toBe(1);
    $entry = JournalEntry::first();
    expect($entry->isBalanced())->toBeTrue()
        ->and($entry->total_debit)->toBe(18000.0)
        ->and($entry->description)->toBe('Beli Nasi Padang di Naufal Dimensi Software');

    // Credit side MUST be E-Wallet GoPay, not Kas Tunai
    $creditItem = $entry->items()->where('credit', '>', 0)->first();
    expect($creditItem->account_id)->toBe($gopay->id)
        ->and($creditItem->account->name)->toBe('E-Wallet GoPay');
});

test('AccountingService smart wallet matching detects wallets from phrases and prepositions', function () {
    $parent = Account::where('code', '1-10000')->first();
    $gopay = Account::firstOrCreate(['code' => '1-10003'], [
        'name' => 'E-Wallet GoPay',
        'type' => AccountType::Asset,
        'category' => AccountCategory::CashAndBank,
        'parent_id' => $parent?->id,
        'is_active' => true,
    ]);

    $accounting = app(AccountingService::class);

    expect($accounting->findPaymentAccount('pakai gopay')->id)->toBe($gopay->id)
        ->and($accounting->findPaymentAccount('pake gopay')->id)->toBe($gopay->id)
        ->and($accounting->findPaymentAccount('beli nasi Padang pakai gopay')->id)->toBe($gopay->id)
        ->and($accounting->detectWalletFromText('nasi goreng via bca')->code)->toBe('1-10002')
        ->and($accounting->detectWalletFromText('tidak ada rekening sama sekali'))->toBeNull();
});

test('image receipt automatically resolves exact wallet by bank account number or e-wallet phone number in OCR text', function () {
    $parent = Account::where('code', '1-10000')->firstOrFail();

    $jagoMain = Account::create([
        'code' => '1-10003',
        'name' => 'Bank Jago / Digital',
        'account_number' => '506673278142',
        'account_holder' => 'Tama',
        'type' => AccountType::Asset,
        'category' => AccountCategory::CashAndBank,
        'parent_id' => $parent->id,
        'is_active' => true,
    ]);

    $jagoTangerang = Account::create([
        'code' => '1-10006',
        'name' => 'Jago (Biaya Tangerang)',
        'account_number' => '506148720886',
        'account_holder' => 'Tama',
        'type' => AccountType::Asset,
        'category' => AccountCategory::CashAndBank,
        'parent_id' => $parent->id,
        'is_active' => true,
    ]);

    $gopay = Account::create([
        'code' => '1-10002-GP',
        'name' => 'E-Wallet GoPay',
        'account_number' => '089648046433',
        'account_holder' => 'Tama',
        'type' => AccountType::Asset,
        'category' => AccountCategory::CashAndBank,
        'parent_id' => $parent->id,
        'is_active' => true,
    ]);

    $dana = Account::create([
        'code' => '1-10004',
        'name' => 'E-Wallet DANA',
        'account_number' => '089648046433',
        'account_holder' => 'Tama',
        'type' => AccountType::Asset,
        'category' => AccountCategory::CashAndBank,
        'parent_id' => $parent->id,
        'is_active' => true,
    ]);

    $shopeepay = Account::create([
        'code' => '1-10005',
        'name' => 'E-Wallet ShopeePay',
        'account_number' => '089648046433',
        'account_holder' => 'Tama',
        'type' => AccountType::Asset,
        'category' => AccountCategory::CashAndBank,
        'parent_id' => $parent->id,
        'is_active' => true,
    ]);

    $accounting = app(AccountingService::class);

    // 1. Exact Jago pocket account number 506148720886 -> Jago (Biaya Tangerang), not generic Bank Jago / Digital
    $ocrJagoTangerang = "Jago Syariah\nEMI SUHAEMI YUSUF\nRp1.500.000\nSumber akun\nTAUFIK MAULANA\nJago 506148720886";
    expect($accounting->findWalletByAccountNumber($ocrJagoTangerang)?->id)->toBe($jagoTangerang->id);

    // 2. Exact Jago main account number 506673278142 (even with Nama Acquirer: DANA on QRIS) -> Bank Jago / Digital
    $ocrJagoMainQris = "Jago Syariah\nKopi AKNK\nRp30.000\nSumber akun\nJago 506673278142\nNama Acquirer\nDANA";
    expect($accounting->findWalletByAccountNumber($ocrJagoMainQris)?->id)->toBe($jagoMain->id);

    // 3. Shared phone number (+62) 896-4804-6433 on Shopee order -> E-Wallet ShopeePay
    $ocrShopee = "Rincian Pesanan\nSPX Standard\nAlamat Pengiriman\nTaufik Maulana (+62) 896-4804-6433\nVoucher Shopee Digunakan\nTotal Pesanan: Rp26.985";
    expect($accounting->findWalletByAccountNumber($ocrShopee)?->id)->toBe($shopeepay->id);

    // 4. Shared phone number 0896-4804-6433 on GoPay / Gojek receipt -> E-Wallet GoPay
    $ocrGopay = "GoPay\nPembayaran GoFood berhasil\nNo. HP: 0896-4804-6433\nTotal: Rp45.000";
    expect($accounting->findWalletByAccountNumber($ocrGopay)?->id)->toBe($gopay->id);

    // 5. E-commerce order with shipping phone 6289648046433 but paid via Jago ("Metode pembayaran: Jago / Jago Syariah") -> Bank Jago / Digital
    $ocrEcommercePaidWithJago = "Detail pesanan\n6289648046433\nMetode pembayaran\nJago / Jago Syariah\nTotal belanja Rp251.200";
    expect($accounting->detectWalletFromText($ocrEcommercePaidWithJago)?->id)->toBe($jagoMain->id);

    // 6. End-to-end Telegram photo upload without wallet in caption ("Bayar kosan") where OCR has Jago 506148720886
    $img = imagecreatetruecolor(100, 100);
    ob_start();
    imagejpeg($img);
    $validImageBytes = ob_get_clean();
    imagedestroy($img);

    Http::fake([
        'https://api.telegram.org/botmock_bot_token/getFile' => Http::response([
            'ok' => true,
            'result' => ['file_id' => 'photo_kosan', 'file_path' => 'photos/kosan.jpg'],
        ], 200),
        'https://api.telegram.org/file/botmock_bot_token/photos/kosan.jpg' => Http::response($validImageBytes, 200),
        'https://api.telegram.org/botmock_bot_token/sendMessage' => Http::response(['ok' => true, 'result' => []], 200),
    ]);

    $mockAi = mock(AiServiceManager::class);
    $mockAi->shouldReceive('processReceiptImage')
        ->once()
        ->with($validImageBytes, 'image/jpeg', 'Bayar kosan')
        ->andReturn([
            'intent' => 'record_expense',
            'parameters' => [
                'amount' => 1500000,
                'description' => 'Bayar Kosan kepada Emi Suhaemi Yusuf',
                'expense_account' => 'Tempat Tinggal, Kos & Sewa',
                'payment_account' => 'Bank Jago / Digital', // AI guessed main Jago instead of Biaya Tangerang
                'date' => '2026-11-01',
            ],
            'ocr_text' => $ocrJagoTangerang,
            'reply_text' => null,
        ]);

    $this->app->instance(AiServiceManager::class, $mockAi);

    $botService = app(TelegramBotService::class);
    $botService->handleUpdate([
        'message' => [
            'message_id' => 888,
            'chat' => ['id' => 123456789],
            'from' => ['id' => 123456789, 'username' => 'testuser'],
            'caption' => 'Bayar kosan',
            'photo' => [
                ['file_id' => 'photo_kosan', 'width' => 800, 'height' => 1200],
            ],
        ],
    ]);

    $entry = JournalEntry::latest('id')->firstOrFail();
    $creditItem = $entry->items()->where('credit', '>', 0)->firstOrFail();
    expect($creditItem->account_id)->toBe($jagoTangerang->id)
        ->and($creditItem->account->name)->toBe('Jago (Biaya Tangerang)');
});
