<?php

namespace VnPayments\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use VnPayments\Data\PaymentResult;
use VnPayments\Enums\IpnOutcome;
use VnPayments\Momo\MomoGateway;
use VnPayments\Vnpay\VnpayGateway;
use VnPayments\Vnpay\VnpaySignature;

/** Chạy đúng cách xử lý IPN được hướng dẫn trong README với database thật. */
class IpnFlowTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->string('reference')->unique();
            $table->unsignedBigInteger('amount');
            $table->string('status')->default('pending');
            $table->string('transaction_id')->nullable();
        });
        DB::table('payments')->insert(['reference' => 'DH-1001', 'amount' => 150000]);

        Route::get('/vnpay/ipn', fn (Request $request, VnpayGateway $vnpay) => $vnpay->handleIpn($request, $this->record(...)));
    }

    private function record(PaymentResult $result): IpnOutcome
    {
        return DB::transaction(function () use ($result) {
            $payment = DB::table('payments')->where('reference', $result->orderId)->lockForUpdate()->first();

            if (! $payment) {
                return IpnOutcome::OrderNotFound;
            }

            if ((int) $payment->amount !== $result->amount) {
                return IpnOutcome::InvalidAmount;
            }

            if ($payment->status !== 'pending') {
                return IpnOutcome::AlreadyConfirmed;
            }

            DB::table('payments')->where('id', $payment->id)->update([
                'status' => $result->status->value,
                'transaction_id' => $result->transactionId,
            ]);

            return IpnOutcome::Confirmed;
        });
    }

    public function test_a_query_records_the_result_when_no_ipn_arrives(): void
    {
        $reply = ['orderId' => 'DH-1001', 'amount' => 150000, 'transId' => 4940497686, 'message' => ''];
        Http::fakeSequence('*/v2/gateway/api/query')
            ->push(['resultCode' => 1000] + $reply)
            ->push(['resultCode' => 0] + $reply);

        $this->record(app(MomoGateway::class)->query('DH-1001'));
        $this->assertSame('pending', DB::table('payments')->value('status'));

        $this->record(app(MomoGateway::class)->query('DH-1001'));
        $this->assertSame('paid', DB::table('payments')->value('status'));
        $this->assertSame('4940497686', DB::table('payments')->value('transaction_id'));
    }

    public function test_a_repeated_ipn_is_recorded_once(): void
    {
        $this->ipn()->assertJsonPath('RspCode', '00');
        $this->ipn()->assertJsonPath('RspCode', '02');

        $payment = DB::table('payments')->first();
        $this->assertSame('paid', $payment->status);
        $this->assertSame('14226112', $payment->transaction_id);
    }

    public function test_a_late_failure_does_not_undo_a_paid_order(): void
    {
        $this->ipn();
        $this->ipn(['vnp_ResponseCode' => '24', 'vnp_TransactionStatus' => '02'])->assertJsonPath('RspCode', '02');

        $this->assertSame('paid', DB::table('payments')->value('status'));
    }

    public function test_wrong_amount_or_order_changes_nothing(): void
    {
        $this->ipn(['vnp_Amount' => '100'])->assertJsonPath('RspCode', '04');
        $this->ipn(['vnp_TxnRef' => 'DH-9999'])->assertJsonPath('RspCode', '01');

        $this->assertSame('pending', DB::table('payments')->value('status'));
    }

    private function ipn(array $override = [])
    {
        $params = $override + [
            'vnp_Amount' => '15000000', 'vnp_ResponseCode' => '00', 'vnp_TmnCode' => 'TESTCODE',
            'vnp_TransactionNo' => '14226112', 'vnp_TransactionStatus' => '00', 'vnp_TxnRef' => 'DH-1001',
        ];

        return $this->get('/vnpay/ipn?'.http_build_query($params + ['vnp_SecureHash' => (new VnpaySignature('test-secret'))->sign($params)]));
    }
}
