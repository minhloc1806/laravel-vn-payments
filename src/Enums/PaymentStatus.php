<?php

namespace VnPayments\Enums;

enum PaymentStatus: string
{
    case Paid = 'paid';
    case Pending = 'pending';
    case Failed = 'failed';

    /** Khách có thể đã bị trừ tiền nhưng cổng chưa xác nhận thành công. Cần người kiểm tra. */
    case NeedsReview = 'needs_review';
}
