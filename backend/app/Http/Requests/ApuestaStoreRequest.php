<?php

namespace App\Http\Requests;

use App\Models\Juego;
use App\Models\Pago;
use App\Services\JuegoPluginManager;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ApuestaStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $rules = [
            // Identidad por slug (preferido) o id legacy; el slug gana en
            // ApuestaService::createApuesta cuando ambos viajan.
            'juego_id' => 'nullable|integer',
            'juego_slug' => 'nullable|string|max:120',
            'amount_bs' => 'required|numeric|min:0',
            'amount_usd' => 'required|numeric|min:0',
            'sorteo_hora' => 'sometimes|date|after_or_equal:now',
            'metodo_pago' => ['nullable', Rule::in(Pago::METODOS_PAGO)],
        ];

        $juego = $this->juegoResuelto();
        if ($juego) {
            $plugin = app(JuegoPluginManager::class)->getPlugin($juego);
            if ($plugin) {
                $rules = array_merge($rules, $plugin->getValidationRules());
            }
        }

        return $rules;
    }

    public function messages(): array
    {
        $messages = [
            'amount_bs.min' => 'El monto en bolívares debe ser mayor o igual a 0.',
            'amount_usd.min' => 'El monto en dólares debe ser mayor o igual a 0.',
            'sorteo_hora.date' => 'La hora del sorteo debe ser una fecha válida.',
        ];

        $juego = $this->juegoResuelto();
        if ($juego) {
            $plugin = app(JuegoPluginManager::class)->getPlugin($juego);
            if ($plugin) {
                $messages = array_merge($messages, $plugin->getValidationMessages());
            }
        }

        return $messages;
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $bs = $this->input('amount_bs');
            $usd = $this->input('amount_usd');

            if ($bs == 0 && $usd == 0) {
                $validator->errors()->add('monto', 'Debe ingresar un monto en Bolívares (BS) o Dólares (USD).');
            }

            if (blank($this->input('juego_slug')) && blank($this->input('juego_id'))) {
                $validator->errors()->add('juego', 'Debe indicar juego_slug o juego_id.');
            }
        });
    }

    private function juegoResuelto(): ?Juego
    {
        $slug = is_string($this->input('juego_slug')) ? trim($this->input('juego_slug')) : '';

        if ($slug !== '') {
            return Juego::where('slug', $slug)->first();
        }

        return Juego::find($this->input('juego_id'));
    }
}
