<?php

namespace App\Modules\Booking\Http\Problems;

use App\Modules\Tenants\Data\PublicContacts;
use App\Platform\Http\Problems\ApiProblem;

/**
 * 422 contact_master (арх. 4.5, 7.5, 7.11): запис онлайн неможливий (клієнт у чорному списку). Текст нейтральний,
 * без згадки про чорний список; розширення contacts — публічні контакти майстра з tenants.contacts
 * (`{phone, instagram: {username, url}, viber: {url}}`, незаповнене — null).
 */
final class ContactMaster extends ApiProblem
{
    public const int STATUS = 422;

    public const string CODE = 'contact_master';

    public function __construct(PublicContacts $contacts)
    {
        parent::__construct(self::STATUS, self::CODE, detail: __('booking.contact_master_detail'), extensions: [
            'contacts' => [
                'phone' => $contacts->phone,
                'instagram' => $contacts->instagramUsername === null ? null : [
                    'username' => $contacts->instagramUsername,
                    'url' => $contacts->instagramUrl(),
                ],
                'viber' => $contacts->viberUrl === null ? null : ['url' => $contacts->viberUrl],
            ],
        ]);
    }
}
