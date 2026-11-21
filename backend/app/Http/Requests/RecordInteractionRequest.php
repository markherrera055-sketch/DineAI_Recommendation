<?php

namespace App\Http\Requests;

use App\Enums\InteractionSource;
use App\Enums\InteractionType;
use App\Enums\Municipality;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RecordInteractionRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * Access is limited to customers by the `role:customer` route middleware. Whether the
     * restaurant is listed is checked in the controller, so hidden restaurants return 404.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * Every event names a listed restaurant except `location_browse`, which names a 2nd
     * District municipality instead. A dish is required for menu clicks, must belong to the
     * restaurant, and is not allowed otherwise. `client_event_id` (a UUID per event) makes
     * retries safe: the same id is stored once per customer.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $locationBrowse = InteractionType::LocationBrowse->value;

        return [
            'restaurant_id' => [Rule::requiredIf($this->input('type') !== $locationBrowse), 'prohibited_if:type,'.$locationBrowse, 'nullable', 'integer'],
            'type' => ['required', Rule::enum(InteractionType::class)->only(InteractionType::clientReportable())],
            'source' => ['nullable', Rule::enum(InteractionSource::class)],
            'menu_item_id' => [
                Rule::requiredIf($this->input('type') === InteractionType::MenuItemClick->value),
                'prohibited_unless:type,'.InteractionType::MenuItemClick->value,
                'nullable',
                'integer',
                Rule::exists('menu_items', 'id')->where('restaurant_id', $this->integer('restaurant_id')),
            ],
            'municipality' => ['required_if:type,'.$locationBrowse, 'prohibited_unless:type,'.$locationBrowse, 'nullable', Rule::in(Municipality::secondDistrictValues())],
            'client_event_id' => ['nullable', 'uuid'],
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
            'type.enum' => 'Please send one of the listed interaction types.',
            'source.enum' => 'Please send one of the listed interaction sources.',
            'menu_item_id.required' => 'Please say which dish was clicked.',
            'menu_item_id.prohibited_unless' => 'A dish can only be sent with a menu click.',
            'menu_item_id.exists' => 'This dish is not on the restaurant’s menu.',
            'restaurant_id.prohibited_if' => 'Exploring a municipality is not about one restaurant.',
            'municipality.required_if' => 'Please say which municipality was explored.',
            'municipality.prohibited_unless' => 'A municipality can only be sent when exploring one.',
            'municipality.in' => 'Please choose one of the 2nd District municipalities.',
            'client_event_id.uuid' => 'The event id must be a UUID.',
        ];
    }
}
