<?php

namespace App\Http\Requests;

use App\Models\Campus;
use Illuminate\Validation\Validator;
use LaravelLegends\PtBrValidator\Rules\Cnpj;

class UpdateCampusRequest extends CampusFormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('campus')) ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<mixed>|string>
     */
    public function rules(): array
    {
        /** @var Campus $campus */
        $campus = $this->route('campus');
        $canEditCnpj = $this->user()?->can('updateCnpj', $campus) ?? false;
        $rules = [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'address' => ['sometimes', 'array:city_id,street,number,complement,neighborhood,zip_code', 'min:1'],
            ...$this->addressRules(partial: true),
            'phone' => ['sometimes', 'required', 'string', 'max:255', $this->phoneRule(), ...$this->uniqueCampusValueWhenChanged('phone', $campus)],
            'internship_office_email' => ['sometimes', 'required', 'string', 'email', 'max:254'],
            'legal_representative_name' => ['sometimes', 'required', 'string', 'max:255'],
            'legal_representative_position' => ['sometimes', 'required', 'string', 'max:255'],
            'insurance_company_name' => ['sometimes', 'required', 'string', 'max:255'],
            'insurance_policy_number' => ['sometimes', 'required', 'string', 'max:255'],
            'min_start_lead_days' => ['sometimes', 'required', 'integer', 'min:0', 'max:365'],
        ];

        if ($canEditCnpj) {
            $rules = [
                'cnpj' => ['sometimes', 'required', 'string', 'size:14', new Cnpj, ...$this->uniqueCampusValueWhenChanged('cnpj', $campus)],
                ...$rules,
            ];
        }

        return $rules;
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        /** @var Campus $campus */
        $campus = $this->route('campus');
        $allowedKeys = ['name', 'address', 'phone', 'internship_office_email', 'legal_representative_name', 'legal_representative_position', 'insurance_company_name', 'insurance_policy_number', 'min_start_lead_days'];

        if ($this->user()?->can('updateCnpj', $campus)) {
            $allowedKeys = [
                ...$allowedKeys,
                'cnpj',
            ];
        }

        return [function (Validator $validator) use ($allowedKeys): void {
            $this->rejectUnexpectedKeys($validator, $allowedKeys);

            $input = $this->all();

            if (array_intersect(array_keys($input), $allowedKeys) === []) {
                $validator->errors()->add('campus', 'Informe ao menos um campo para atualizar.');
            }
        }];
    }
}
