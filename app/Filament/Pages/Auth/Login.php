<?php

namespace App\Filament\Pages\Auth;

use Filament\Actions\Action;
use Filament\Forms\Components\Component;
use Filament\Pages\Auth\Login as BaseLogin;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;

/**
 * Filament's login with Arabic wording. The showroom around it is
 * resources/views/filament/components/login-scene.blade.php.
 */
class Login extends BaseLogin
{
    public function getTitle(): string|Htmlable
    {
        return 'تسجيل الدخول';
    }

    public function getHeading(): string|Htmlable
    {
        return 'منوّر المعرض';
    }

    public function getSubheading(): string|Htmlable|null
    {
        return 'سجّل دخولك وابدأ يومك.';
    }

    protected function getEmailFormComponent(): Component
    {
        return parent::getEmailFormComponent()->label('الإيميل')->extraInputAttributes(['dir' => 'ltr'], merge: true);
    }

    protected function getPasswordFormComponent(): Component
    {
        return parent::getPasswordFormComponent()->label('كلمة السر')->extraInputAttributes(['dir' => 'ltr'], merge: true);
    }

    protected function getRememberFormComponent(): Component
    {
        return parent::getRememberFormComponent()->label('افتكرني على الجهاز ده');
    }

    protected function getAuthenticateFormAction(): Action
    {
        return parent::getAuthenticateFormAction()->label('دخول');
    }

    protected function throwFailureValidationException(): never
    {
        throw ValidationException::withMessages([
            'data.email' => 'الإيميل أو كلمة السر مش صح. راجعهم وجرّب تاني.',
        ]);
    }
}
