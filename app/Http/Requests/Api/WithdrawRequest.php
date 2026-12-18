<?php

namespace App\Http\Requests\Api;

use App\Rules\WalletAddress;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class WithdrawRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->attributes->has('merchant');
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'address' => ['required', 'string', new WalletAddress()],
            'amount' => ['required', 'string', 'regex:/^[0-9]{1,8}(?:\.[0-9]{1,8})?$/D'],
            'currency' => 'required|string|min:3|max:20',
            'currency_to' => 'nullable|string|exists:currencies,name',
            'user_id' => 'required|integer',
            'transaction_id' => 'required|string|max:128',
        ];
    }


    protected function failedValidation(\Illuminate\Contracts\Validation\Validator $validator): void
    {
        throw new HttpResponseException(
            response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422)
        );
    }
}
