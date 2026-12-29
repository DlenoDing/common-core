<?php

declare(strict_types=1);

namespace Dleno\CommonCore\Exception;

/** 业务回调失败，重投也没有收到发布确认。 */
final class RpcRetryUnconfirmed extends ServerException
{
}
