<?php
namespace WaffoPancake\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WaffoPancake\Native\Offer;
use WaffoPancake\Native\Payments;

final class NativeTest extends TestCase
{
    public function test_plan_versions_and_trial_prices(): void
    {
        $base = ['product'=>9,'period'=>'weekly','price'=>'8.00','days'=>7,'trial'=>'1.00','currency'=>'USD','tax'=>'ebook'];
        foreach (['product'=>10,'period'=>'monthly','price'=>'9.00','days'=>8,'trial'=>'0.00','currency'=>'EUR','tax'=>'saas'] as $key=>$value) {
            self::assertNotSame(Offer::version($base), Offer::version([$key=>$value]+$base));
        }
        self::assertTrue(Offer::valid($base));
        self::assertFalse(Offer::valid(['trial'=>'0.001']+$base));
        self::assertFalse(Offer::valid(['days'=>0]+$base));
        foreach (['period'=>'daily','price'=>'0','trial'=>'8.00','days'=>366] as $key=>$value) {
            self::assertFalse(Offer::valid([$key=>$value]+$base));
        }
    }

    public function test_rights_stop_at_exact_instant(): void
    {
        $state = ['status'=>'canceling','end'=>1000,'period'=>2,'paid'=>2];
        self::assertTrue(Payments::access($state,999));
        self::assertFalse(Payments::access($state,1000));
        foreach (['paid'=>1,'refunded'=>true,'status'=>'canceled'] as $key=>$value) {
            self::assertFalse(Payments::access([$key=>$value]+$state,999));
        }
        self::assertFalse(Payments::access(['status'=>'pending']+$state,999));
        self::assertTrue(Payments::access(['status'=>'trialing']+$state,999));
    }

    public function test_period_end_cancellation_respects_the_verified_term(): void
    {
        $state = ['status'=>'canceled','cancelEffectiveMode'=>'period_end','end'=>1000,'period'=>2,'paid'=>2];
        self::assertTrue(Payments::access($state,999));
        self::assertFalse(Payments::access($state,1000));
        self::assertFalse(Payments::access($state,1001));
        foreach ([
            ['cancelEffectiveMode'=>null], ['cancelEffectiveMode'=>'now'], ['cancelEffectiveMode'=>'unknown'],
            ['status'=>'canceling','cancelEffectiveMode'=>'now'], ['status'=>'expired'], ['status'=>'closed'],
            ['successor'=>'ORD_replacement'], ['refunded'=>true], ['paid'=>1], ['paid'=>0], ['end'=>0],
        ] as $override) {
            self::assertFalse(Payments::access($override+$state,999), json_encode($override));
        }
        self::assertTrue(Payments::access(['status'=>'canceling','successor'=>'ORD_scheduled']+$state,999));
    }

    public function test_switch_requires_another_product_in_the_same_group_and_currency(): void
    {
        $basic = ['product'=>1,'group'=>'courses','currency'=>'USD'];
        $plus = ['product'=>2] + $basic;
        self::assertTrue(Offer::switchable($basic, $plus));
        self::assertFalse(Offer::switchable($basic, $basic));
        self::assertFalse(Offer::switchable($basic, ['group'=>'books'] + $plus));
        self::assertFalse(Offer::switchable($basic, ['currency'=>'EUR'] + $plus));
        self::assertFalse(Offer::switchable(['group'=>''] + $basic, ['group'=>''] + $plus));
        self::assertTrue(Offer::related(['group'=>''] + $basic, $basic));
    }

    public function test_scheduled_change_ignores_a_card_check_when_the_real_payment_arrives(): void
    {
        $plan = ['origin'=>'ORD_A','price'=>'5.00','currency'=>'USD','codes'=>false,'grant_trial'=>false];
        $check = ['status'=>'succeeded','orderId'=>'ORD_B','testMode'=>true,'periodNumber'=>null,
            'id'=>'PAY_check','isFullyRefunded'=>true,'pspAmountDetails'=>['currency'=>'USD','amount'=>'0.00'],
            'snapshotAmountDetails'=>['currency'=>'USD','listTotal'=>'0.00','total'=>'0.00','phase'=>'special']];
        $paid = ['periodNumber'=>1,'id'=>'PAY_new','isFullyRefunded'=>false,
            'pspAmountDetails'=>['currency'=>'USD','amount'=>'5.00'],
            'snapshotAmountDetails'=>['currency'=>'USD','listTotal'=>'5.00','total'=>'5.00','phase'=>'regular']] + $check;
        $row = ['status'=>'active','id'=>'ORD_B','testMode'=>true,'payments'=>[$check,$paid]];
        self::assertSame([1=>'PAY_new'],array_map(static fn($p)=>$p['id'],Payments::verified($plan,$row)));
    }

    public function test_proration_needs_a_settled_payment_and_scheduled_verification_never_grants_access(): void
    {
        $plan = ['origin'=>'ORD_A','price'=>'10.00','currency'=>'USD','codes'=>false,'grant_trial'=>false];
        $payment = ['status'=>'succeeded','orderId'=>'ORD_B','testMode'=>true,'periodNumber'=>1,
            'id'=>'PAY_A','isFullyRefunded'=>false,'pspAmountDetails'=>['currency'=>'USD','amount'=>'5.00'],
            'snapshotAmountDetails'=>['currency'=>'USD','listTotal'=>'5.00','total'=>'5.00','phase'=>'regular']];
        $row = ['status'=>'active','id'=>'ORD_B','testMode'=>true,'payments'=>[$payment]];
        self::assertSame('5.00', Payments::verified($plan,$row)[1]['amount']);
        $row['payments'][0]['pspAmountDetails']['amount'] = '0.00';
        self::assertSame([], Payments::verified($plan, ['status'=>'pending']+$row));
        $this->expectException(\RuntimeException::class);
        Payments::verified($plan, $row);
    }

    public function test_two_distinct_charges_for_one_period_require_review(): void
    {
        $plan = ['origin'=>'','price'=>'6.00','currency'=>'USD','codes'=>true,'grant_trial'=>false];
        $payment = ['status'=>'succeeded','orderId'=>'ORD_B','testMode'=>true,'periodNumber'=>1,
            'id'=>'PAY_A','isFullyRefunded'=>false,'pspAmountDetails'=>['currency'=>'USD','amount'=>'4.80'],
            'snapshotAmountDetails'=>['currency'=>'USD','listTotal'=>'6.00','discountAmount'=>'1.20','total'=>'4.80']];
        $row = ['status'=>'active','id'=>'ORD_B','testMode'=>true,'payments'=>[$payment]];
        self::assertSame('4.80',Payments::verified($plan,$row)[1]['amount']);
        $row['payments'][] = ['id'=>'PAY_B']+$payment;
        $this->expectException(\RuntimeException::class);
        Payments::verified($plan, $row);
    }
}
