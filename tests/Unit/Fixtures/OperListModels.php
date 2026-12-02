<?php

namespace Ronu\RestGenericClass\Tests\Unit\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * The pilot's "system logs" shape (OperListRelationsTest): a log belongs to a user, a user to a
 * role. Both soft-delete; the user hides its password.
 */
class OperLog extends Model
{
    use SoftDeletes;

    protected $table = 'oper_system_logs';
    public $timestamps = false;
    protected $guarded = [];

    // 'role' is a method but not a filterable relation.
    public const RELATIONS = ['user'];

    public function user()
    {
        return $this->belongsTo(OperLogUser::class, 'user_id');
    }

    public function role()
    {
        return $this->belongsTo(OperLogRole::class, 'role_id');
    }
}

class OperLogUser extends Model
{
    use SoftDeletes;

    protected $table = 'oper_users';
    public $timestamps = false;
    protected $guarded = [];
    protected $hidden = ['password'];

    public const RELATIONS = ['role', 'logs'];

    public function role()
    {
        return $this->belongsTo(OperLogRole::class, 'role_id');
    }

    public function logs()
    {
        return $this->hasMany(OperLog::class, 'user_id');
    }
}

class OperLogRole extends Model
{
    protected $table = 'oper_roles';
    public $timestamps = false;
    protected $guarded = [];

    public const RELATIONS = [];
}
