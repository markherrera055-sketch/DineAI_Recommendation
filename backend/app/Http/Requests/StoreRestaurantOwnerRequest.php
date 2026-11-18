<?php

namespace App\Http\Requests;

use App\Enums\AccountStatus;
use App\Rules\ContactNumber;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * A restaurant owner account created by an administrator.
 *
 * The owner must be linked to a restaurant that already exists (`restaurant_id`), so no
 * restaurant record is created here. Only non-archived restaurants without an owner can be
 * chosen (one owner per restaurant); App\Services\RestaurantManager re-checks this under a
 * row lock. `status` is Active (approved) or Inactive (suspended: cannot sign in).
 */
class StoreRestaurantOwnerRequest extends RegisterRequest
{
    /** Pending and rejected only apply to the retired self-registration flow. */
    public const STATUSES = [AccountStatus::Approved->value, AccountStatus::Suspended->value];

    /**
     * Get the validation rules that apply to the request.
     *
     * Access is limited to administrators by the `role:admin` route middleware.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'contact_number' => ['required', 'string', new ContactNumber],
            'restaurant_id' => [
                'required',
                'integer',
                Rule::exists('restaurants', 'id')->whereNull('owner_id')->whereNull('deleted_at'),
            ],
            'status' => ['required', Rule::in(self::STATUSES)],
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...parent::messages(),
            'restaurant_id.required' => 'Please choose the restaurant this owner manages.',
            'restaurant_id.exists' => 'This restaurant already has an owner or has been archived. Please choose another one.',
            'status.in' => 'Please choose Active or Inactive.',
        ];
    }

    /**
     * Get custom attribute names for validator errors.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            ...parent::attributes(),
            'name' => "owner's full name",
            'contact_number' => 'contact number',
            'restaurant_id' => 'restaurant',
            'status' => 'account status',
        ];
    }
}
