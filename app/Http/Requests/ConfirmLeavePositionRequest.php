<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ConfirmLeavePositionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'note' => ['required', 'string', 'max:1000', 'regex:/\S/u'],
            'company_id' => ['prohibited'],
            'confirmation_actor_id' => ['prohibited'],
            'confirmation_recorded_at' => ['prohibited'],
            'proposed_amount' => ['prohibited'],
            'period_start' => ['prohibited'],
            'period_end' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'note.required' => 'A confirmation needs a note.',
            'note.regex' => 'A confirmation needs a note.',
            'confirmation_actor_id.prohibited' => 'The confirmer is the signed-in user.',
            'confirmation_recorded_at.prohibited' => 'The confirmation time is recorded by the server.',
            'proposed_amount.prohibited' => 'Confirmation does not change the recorded position.',
            'period_start.prohibited' => 'Confirmation does not change the recorded position.',
            'period_end.prohibited' => 'Confirmation does not change the recorded position.',
        ];
    }
}
