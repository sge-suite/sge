<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Prazo mínimo de antecedência para início do estágio (em dias corridos)
    |--------------------------------------------------------------------------
    |
    | Valor provisório (7 dias corridos) aguardando definição final do Setor
    | de Estágios (Francisco). Alterar este valor — ou a variável de ambiente
    | SGE_INTERNSHIP_MIN_START_LEAD_DAYS — atualiza automaticamente a
    | validação no servidor, o limite do formulário e as mensagens exibidas.
    |
    */
    'min_start_lead_days' => (int) env('SGE_INTERNSHIP_MIN_START_LEAD_DAYS', 7),
];
