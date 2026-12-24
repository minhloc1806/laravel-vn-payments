<?php

namespace VnPayments\Enums;

/** Kết quả ứng dụng trả về sau khi xử lý IPN. Package tự đổi sang phản hồi mà từng cổng yêu cầu. */
enum IpnOutcome
{
    case Confirmed;
    case AlreadyConfirmed;
    case OrderNotFound;
    case InvalidAmount;
}
