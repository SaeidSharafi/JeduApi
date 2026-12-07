<?php

declare(strict_types=1);

namespace App\Data\Admin\Refund;

use App\Data\Transformer\TranslatableEnumData;
use App\Enums\Order\RefundStatusEnum;
use App\Models\Refund;
use Hekmatinasser\Verta\Verta;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Attributes\WithTransformer;
use Spatie\LaravelData\Casts\EnumCast;
use Spatie\LaravelData\Data;

/**
 * One refund row as seen from its order.
 *
 * `RefundData` embeds the full order that owns the refund, which would recurse
 * inside the order payload; this is the same money without the back-reference.
 */
final class OrderRefundData extends Data
{
    public function __construct(
        public readonly int $id,
        public readonly int $order_item_id,
        public readonly int $amount,
        public readonly int $deduction_amount,
        #[WithCast(EnumCast::class), WithTransformer(TranslatableEnumData::class)]
        public readonly RefundStatusEnum $status,
        public readonly ?string $note,
        public readonly ?string $admin_notes,
        public ?Verta $created_at,
        public ?Verta $updated_at,
    ) {}

    public static function fromModel(Refund $refund): self
    {
        return new self(
            id: (int) $refund->id,
            order_item_id: (int) $refund->order_item_id,
            amount: (int) $refund->amount,
            deduction_amount: (int) ($refund->deduction_amount ?? 0),
            status: $refund->status,
            note: $refund->note,
            admin_notes: $refund->admin_notes,
            created_at: $refund->created_at ? Verta::instance($refund->created_at->toDateTime()) : null,
            updated_at: $refund->updated_at ? Verta::instance($refund->updated_at->toDateTime()) : null,
        );
    }
}
