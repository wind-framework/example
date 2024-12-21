<?php

namespace App\Model;

use Wind\Base\Context;
use Wind\Db\Model;
use Wind\Web\Authenticatable;

class User extends Model implements Authenticatable
{

    public static function retrieveById($id): ?User
    {
        return self::find($id);
    }

    public static function current(): ?User
    {
        $user = Context::getOrDefault('auth_user_instance', null);

        if ($user === null && Context::has('auth_user_id')) {
            $id = Context::get('auth_user_id');
            $user = self::retrieveById($id);
            if ($user) {
                Context::set('auth_user_instance', $user);
                return $user;
            }
        }

        return null;
    }

}
