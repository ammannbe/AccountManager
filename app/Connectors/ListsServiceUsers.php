<?php

namespace App\Connectors;

/**
 * Connectors that list the users of their service themselves (in connectors:check) instead of an
 * app reporting them through the API. Their rows in service_users are deleted through the person's
 * access (deprovision), never with app_user.deleted (that is for apps only).
 */
interface ListsServiceUsers {}
