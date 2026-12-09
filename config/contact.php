<?php

/*
 * Dokan's own contact details, shown on the public site (contact page,
 * footer) and in the terms and privacy pages. Anything left empty is simply
 * not shown, so the site never displays a placeholder number.
 */

return [
    'email' => env('CONTACT_EMAIL'),
    'phone' => env('CONTACT_PHONE'),          // e.g. +880 9610-123456
    'whatsapp' => env('CONTACT_WHATSAPP'),    // e.g. +880 1711-123456
    'address' => env('CONTACT_ADDRESS'),      // one line, or several separated by "|"
    'hours' => env('CONTACT_HOURS', 'Sun–Thu, 10am–7pm (Dhaka time)'),

    // The business behind Dokan, named in the terms and privacy policy.
    'company' => env('CONTACT_COMPANY', 'Dokan'),
];
