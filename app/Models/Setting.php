<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * One setting an admin changed on screen (key => value). Only the keys whitelisted in App\Support\Settings are
 * ever read or written by the application; changes go through App\Actions\ChangeSetting, which audits them.
 */
#[Fillable(['key', 'value'])]
class Setting extends Model {}
