<?php

namespace App\Console\Commands;

use App\Actions\AdministrativeAffiliationTransaction;
use App\Actions\CreateAdministrativeAffiliation;
use App\Enums\AffiliationType;
use App\Helpers\DigitsHelper;
use App\Models\User;
use App\Rules\RegistrationNumberBelongsToUser;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use LaravelLegends\PtBrValidator\Rules\Cpf;
use Throwable;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\text;

#[Signature('admin:create')]
#[Description('Cria um vínculo ativo de Administrador do Sistema.')]
class CreateAdmin extends Command
{
    public function handle(CreateAdministrativeAffiliation $create, AdministrativeAffiliationTransaction $transaction): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('Este comando precisa de um terminal interativo.');

            return self::FAILURE;
        }

        try {
            $cpf = $this->askCpf($transaction);
            $existingUser = User::query()->where('cpf', $cpf)->first();

            if ($existingUser === null) {
                $name = $this->askText(
                    'Nome completo',
                    'name',
                    ['required', 'string', 'max:255'],
                    transform: static fn (string $value): string => trim($value),
                );
                $accountEmail = $this->askEmail('E-mail da conta', checkUserUniqueness: true);
                $affiliationEmail = $accountEmail;
            } else {
                $name = $existingUser->name;
                $accountEmail = $existingUser->email;
                $affiliationEmail = $this->askEmail('E-mail do vínculo', checkUserUniqueness: false);
            }

            $registrationNumber = $this->askText(
                'Matrícula',
                'registration_number',
                ['bail', 'required', 'string', 'max:255', new RegistrationNumberBelongsToUser($existingUser?->id)],
                transform: static fn (string $value): string => trim($value),
            );
            $this->newLine();
            $this->table(['Campo', 'Valor'], [
                ['Nome', $name],
                ['CPF', $cpf],
                ['E-mail da conta', $accountEmail],
                ['E-mail do vínculo', $affiliationEmail],
                ['Número de registro', $registrationNumber],
                ['Vínculo', AffiliationType::SystemAdministrator->label()],
            ]);

            $confirmation = $existingUser === null
                ? 'Criar esta conta e seu vínculo administrador?'
                : 'Adicionar o vínculo administrador a esta conta?';

            if (! confirm($confirmation, default: false)) {
                $this->comment('Criação cancelada. Nenhum registro foi criado.');

                return self::FAILURE;
            }

            $create->handle([
                'cpf' => $cpf,
                'name' => $name,
                'email' => $affiliationEmail,
                'type' => AffiliationType::SystemAdministrator->value,
                'registration_number' => $registrationNumber,
            ]);
        } catch (ValidationException $exception) {
            $this->error($exception->validator->errors()->first());

            return self::FAILURE;
        } catch (Throwable) {
            $this->error('Não foi possível criar o administrador. Nenhum novo registro foi mantido.');

            return self::FAILURE;
        }

        $this->info($existingUser === null
            ? 'Conta Administrador do Sistema criada com sucesso. O convite para definir a senha foi enfileirado.'
            : 'Vínculo de Administrador do Sistema adicionado. Os avisos foram enfileirados para a conta e o vínculo.');

        return self::SUCCESS;
    }

    /**
     * Prompt for a value and validate it before accepting the response.
     *
     * @param  array<int, mixed>  $rules
     */
    private function askText(string $label, string $attribute, array $rules, ?\Closure $transform = null): string
    {
        $value = text(
            $label,
            required: true,
            validate: fn (string $value): ?string => $this->validationError($attribute, $transform === null ? $value : $transform($value), $rules),
            transform: $transform,
        );

        return $transform === null ? $value : $transform($value);
    }

    private function askCpf(AdministrativeAffiliationTransaction $transaction): string
    {
        return text(
            'CPF (11 dígitos)',
            required: true,
            validate: function (string $value) use ($transaction): ?string {
                $cpf = DigitsHelper::only($value);
                $error = $this->validationError('cpf', $cpf, ['bail', 'required', 'string', 'regex:/^[0-9]{11}$/', new Cpf]);

                if ($error !== null) {
                    return $error;
                }

                $user = User::query()->where('cpf', $cpf)->first();

                if ($user !== null) {
                    try {
                        $transaction->assertNoActiveDuplicate($user, AffiliationType::SystemAdministrator, null);
                    } catch (ValidationException $exception) {
                        return $exception->validator->errors()->first();
                    }
                }

                return null;
            },
            transform: static fn (string $value): string => DigitsHelper::only($value),
        );
    }

    private function askEmail(string $label, bool $checkUserUniqueness): string
    {
        $value = text(
            $label,
            required: true,
            validate: function (string $value) use ($checkUserUniqueness): ?string {
                $email = mb_strtolower(trim($value));
                $error = $this->validationError('email', $email, [
                    'required',
                    'string',
                    'email:rfc',
                    'regex:/^[^@\\s]+@[^@\\s.]+(?:\\.[^@\\s.]+)+$/',
                    'max:255',
                ]);

                if ($error !== null) {
                    return $error;
                }

                return $checkUserUniqueness && User::query()->whereRaw('LOWER(email) = ?', [$email])->exists()
                    ? 'Este e-mail já está cadastrado.'
                    : null;
            },
            transform: static fn (string $value): string => mb_strtolower(trim($value)),
        );

        return mb_strtolower(trim($value));
    }

    /**
     * @param  array<int, mixed>  $rules
     */
    private function validationError(string $attribute, string $value, array $rules): ?string
    {
        $message = Validator::make([$attribute => $value], [$attribute => $rules])
            ->errors()
            ->first($attribute);

        return $message === '' ? null : $message;
    }
}
