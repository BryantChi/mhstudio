<?php

use App\Models\Client;
use App\Models\Contract;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/*
 * 客戶回簽檔：送出前後上傳 = 簽署（轉已簽署）；執行中只是補上傳檔案。
 * 紙本先簽、掃描檔晚到很常見，執行中若傳不了就永遠缺存證；
 * 但補上傳若把狀態改回已簽署，會繞過狀態機讓執行中的合約倒退。
 */

function makeSignableContract(array $overrides = []): Contract
{
    if (! auth()->check()) {
        test()->actingAs(User::create([
            'name' => '測試人員',
            'email' => 'tester'.uniqid().'@example.com',
            'password' => 'password',
        ]));
    }

    return Contract::create(array_merge([
        'client_id' => Client::create(['name' => '測試客戶'])->id,
        'title' => '測試合約',
        'content' => '內容',
        'type' => 'service',
        'status' => 'active',
        'currency' => 'TWD',
    ], $overrides));
}

function signedPdf(): UploadedFile
{
    return UploadedFile::fake()->create('signed.pdf', 100, 'application/pdf');
}

it('執行中的合約詳情頁提供補上傳回簽檔', function () {
    $contract = makeSignableContract(['signed_at' => '2026-10-01 10:00:00']);

    $this->withoutVite();
    $this->get(route('admin.contracts.show', $contract))
        ->assertOk()
        ->assertSee(route('admin.contracts.sign', $contract), false)
        ->assertSee('上傳回簽檔')
        // 執行中已過簽署階段，不該再出現「標記為已簽署」
        ->assertDontSee('標記為已簽署');
});

it('執行中補上傳回簽檔只存檔案，狀態維持執行中、簽署時間不變', function () {
    Storage::fake('public');
    $contract = makeSignableContract(['signed_at' => '2026-10-01 10:00:00']);

    $this->post(route('admin.contracts.sign', $contract), ['signed_document' => signedPdf()])
        ->assertSessionHasNoErrors();

    $contract->refresh();
    expect($contract->status)->toBe('active')
        ->and($contract->signed_at->toDateTimeString())->toBe('2026-10-01 10:00:00')
        ->and($contract->signed_document_uploaded_at)->not->toBeNull();
    Storage::disk('public')->assertExists($contract->signed_document_path);
});

it('執行中送出時沒附檔會被擋下', function () {
    // 執行中沒有「標記為已簽署」可言，空送出等於什麼都沒做，應提示要選檔案
    $contract = makeSignableContract();

    $this->post(route('admin.contracts.sign', $contract), [])
        ->assertSessionHasErrors('signed_document');
});

it('重新上傳回簽檔會刪除舊檔，不留孤兒檔', function () {
    Storage::fake('public');
    $contract = makeSignableContract();

    $this->post(route('admin.contracts.sign', $contract), ['signed_document' => signedPdf()]);
    $oldPath = $contract->refresh()->signed_document_path;

    $this->post(route('admin.contracts.sign', $contract), ['signed_document' => signedPdf()]);
    $newPath = $contract->refresh()->signed_document_path;

    expect($newPath)->not->toBe($oldPath);
    Storage::disk('public')->assertMissing($oldPath);
    Storage::disk('public')->assertExists($newPath);
});

it('已完成的合約不能補上傳回簽檔', function () {
    // 已完成鎖住是刻意的：避免改動已結案的紀錄（與上線日／交件日的鎖定一致）
    Storage::fake('public');
    $contract = makeSignableContract(['status' => 'completed']);

    $this->withoutVite();
    $this->get(route('admin.contracts.show', $contract))
        ->assertOk()
        ->assertDontSee(route('admin.contracts.sign', $contract), false);

    $this->post(route('admin.contracts.sign', $contract), ['signed_document' => signedPdf()]);

    expect($contract->refresh()->signed_document_path)->toBeNull()
        ->and($contract->status)->toBe('completed');
});

it('已送出的合約上傳回簽檔後轉為已簽署', function () {
    Storage::fake('public');
    $contract = makeSignableContract(['status' => 'sent']);

    $this->post(route('admin.contracts.sign', $contract), ['signed_document' => signedPdf()])
        ->assertSessionHasNoErrors();

    $contract->refresh();
    expect($contract->status)->toBe('signed')
        ->and($contract->signed_at)->not->toBeNull();
    Storage::disk('public')->assertExists($contract->signed_document_path);
});
