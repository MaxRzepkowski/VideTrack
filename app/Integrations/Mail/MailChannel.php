<?php

namespace App\Integrations\Mail;

use App\Models\NotificationChannel;
use App\Models\User;
use App\Notifications\Channels\ChannelText;
use App\Notifications\Channels\Contracts\ChannelDriver;
use App\Notifications\Channels\Data\ChannelDigest;
use App\Notifications\Channels\Data\ChannelKind;
use App\Notifications\Channels\Data\ChannelMessage;
use App\Support\Delivery\DeliveryAnswer;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * Notifications by e-mail, sent by the instance's own mail settings (the ones
 * the password reset uses) to the address of the channel's account, the one
 * the reset goes to too. A channel names no address of its own, so it mails
 * nobody the account itself would not. The headline is
 * the subject, the facts and the link the text.
 */
final readonly class MailChannel implements ChannelDriver
{
    public const CODE = 'mail';

    public function __construct(private ChannelText $text) {}

    public function kinds(): array
    {
        return [new ChannelKind(
            code: self::CODE,
            label: __('settings.email_from_this_instance'),
            fields: [],
            popular: true,
            note: __('settings.mail_goes_to_the_account_address'),
        )];
    }

    public function rules(string $kind): array
    {
        return [];
    }

    public function configure(string $kind, array $values, User $owner): array
    {
        return [];
    }

    public function deliver(ChannelMessage $message, NotificationChannel $channel): DeliveryAnswer
    {
        return $this->send($this->address($channel), $message->title, $this->text->message($message));
    }

    public function deliverDigest(ChannelDigest $digest, NotificationChannel $channel): array
    {
        return [$this->send($this->address($channel), $digest->heading, $this->text->digest($digest))];
    }

    private function address(NotificationChannel $channel): string
    {
        return $channel->loadMissing('user')->user->email;
    }

    private function send(string $address, string $subject, string $body): DeliveryAnswer
    {
        try {
            Mail::raw($body, fn (Message $mail) => $mail->to($address)->subject($subject));
        } catch (TransportExceptionInterface) {
            return DeliveryAnswer::Unavailable;
        }

        return DeliveryAnswer::Delivered;
    }
}
