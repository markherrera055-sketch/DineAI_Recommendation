<?php

namespace App\Http\Requests;

use App\Enums\InteractionSource;
use App\Enums\InteractionType;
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
     * A dish is required for menu clicks, must belong to the restaurant, and is not allowed otherwise.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'restaurant_id' => ['required', 'integer'],
            'type' => ['required', Rule::enum(InteractionType::class)->only(InteractionType::clientReportable())],
            'source' => ['nullable', Rule::enum(InteractionSource::class)],
            'menu_item_id' => [
                Rule::requiredIf($this->input('type') === InteractionType::MenuItemClick->value),
                'prohibited_unless:type,'.InteractionType::MenuItemClick->value,
                'nullable',
                'integer',
                Rule::exists('menu_items', 'id')->where('restaurant_id', $this->integer('restaurant_id')),
            ],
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
        ];
    }
}
