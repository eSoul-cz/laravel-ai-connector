<?php

declare(strict_types=1);

namespace App\Domain\AiConnector;

/** Why a tool call was refused before the tool ran. The case is what the audit log keeps; the message is what the assistant is told. */
enum Denial: string
{
    case NotConnected = 'not_connected';
    case ConnectorOff = 'connector_off';
    case UserBlocked = 'user_blocked';
    case NotPermitted = 'not_permitted';
    case ReadOnly = 'read_only';

    public function message(): string
    {
        return match ($this) {
            self::NotConnected => 'This connection is not signed in. Connect the assistant again.',
            self::ConnectorOff => 'The connector is switched off in this application.',
            self::UserBlocked => 'The connector is disabled for your account. Ask an administrator.',
            self::NotPermitted => 'Your account may not use the connector any more. Ask an administrator.',
            self::ReadOnly => 'This connection is read only. Disconnect it and connect again with the level "read and propose changes" to make changes.',
        };
    }
}
