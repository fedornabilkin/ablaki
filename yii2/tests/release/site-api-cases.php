<?php

// The published legacy site rules have no verb filter. Keep their actual behavior visible.
$siteTx = $db->beginTransaction();
try {
    foreach (['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'] as $method) {
        [$status, , $invalid] = fixtureApiRequest($method, 'login', null);
        authResponseCheck($status === 401 && property_exists($invalid, 'errors'), "$method login validates credentials");
        [$status, , $invalid] = fixtureApiRequest($method, 'login-key/missing', null);
        authResponseCheck($status === 401 && is_string($invalid->errors), "$method login-key validates credentials");
        [$status, , $invalid] = fixtureApiRequest($method, 'registration', null);
        authResponseCheck($status === 200 && $invalid->result === false && is_object($invalid->errors),
            "$method registration returns field errors on an empty form");
        foreach ([null, 'invalid-member'] as $credential) {
            authResponseCheck(fixtureApiRequest($method, 'logout', $credential)[0] === 401, "$method logout requires a member");
        }
    }

    [$status, , $login] = fixtureApiRequest('POST', 'login', null, [], ['login' => 'FixtureUser', 'password' => 'fixture-password']);
    authResponseCheck($status === 200 && is_string($login->token) && $login->user->id === 1, 'login URL returns member and token');
    [$status, , $byKey] = fixtureApiRequest('GET', 'login-key/' . $login->token, null);
    authResponseCheck($status === 200 && $byKey->user->id === 1 && is_string($byKey->token) && $byKey->token !== $login->token,
        'login-key URL rotates the credential');
    [$status, , $loggedOut] = fixtureApiRequest('POST', 'logout', $byKey->token);
    authResponseCheck($status === 200 && $loggedOut === true, 'authenticated logout URL succeeds');
    authResponseCheck(fixtureApiRequest('POST', 'logout', $byKey->token)[0] === 401, 'logout revokes the submitted token');
} finally {
    $siteTx->rollBack();
}
