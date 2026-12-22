<?php

return [
    /*
     * Adresses des développeurs autorisés à intervenir en production.
     * Vide par défaut : le centre de sécurité affiche alors une liste vide.
     */
    'developer_emails' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('SECURITY_DEVELOPER_EMAILS', ''))
    ))),

    /*
     * Double authentification obligatoire pour les rôles sensibles (Lot 9 / P6).
     */
    'enforce_two_factor' => (bool) env('SECURITY_ENFORCE_2FA', true),
];
