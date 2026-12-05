<?php

namespace App\Http\Requests\Movimentacoes;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Mês cujo saldo será enviado para o mês seguinte. O valor não vem da requisição: é calculado no backend.
 */
class EnviarSaldoRequest extends FormRequest
{
    /**
     * Qualquer usuário autenticado pode enviar o próprio saldo.
     *
     * @return bool Sempre true; a rota já exige autenticação.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Regras de validação do mês e do ano de origem.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string> Regras por campo.
     */
    public function rules(): array
    {
        return [
            'mes' => ['required', 'integer', 'between:1,12'],
            'ano' => ['required', 'integer', 'min:2000', 'max:9999'],
        ];
    }

    /**
     * Mensagens de erro de validação em português.
     *
     * @return array<string, string> Mensagem por regra de cada campo.
     */
    public function messages(): array
    {
        return [
            'mes.required' => 'O mês é obrigatório.',
            'mes.integer' => 'O mês deve ser um número inteiro.',
            'mes.between' => 'O mês deve estar entre 1 e 12.',
            'ano.required' => 'O ano é obrigatório.',
            'ano.integer' => 'O ano deve ser um número inteiro.',
            'ano.min' => 'O ano deve ser 2000 ou posterior.',
            'ano.max' => 'O ano informado é inválido.',
        ];
    }
}
