<?php

namespace App\Http\Requests;

use App\Models\Lease;
use App\Support\RentInvoiceWorkflowInput;
use Illuminate\Foundation\Http\FormRequest;

class UpdateRentInvoiceWorkflowRequest extends FormRequest
{
    public function authorize(): bool
    {
        $entity = $this->route('businessEntity');

        return $entity !== null && $this->user()?->can('update', $entity);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return RentInvoiceWorkflowInput::rules();
    }

    /**
     * @return array<string, mixed>
     */
    public function workflowAttributes(Lease $lease): array
    {
        return RentInvoiceWorkflowInput::validated($this, $lease);
    }
}
