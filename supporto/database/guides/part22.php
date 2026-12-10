<?php

// Domanda frequente del gestionale sui fondi e la chiusura dell'anno (rilascio contabilità del 9/12).
// Da pubblicare solo quando il Gestionale conferma la produzione accesa.
return [
    [
        'topic' => 'domande-frequenti', 'section' => 'Uso quotidiano', 'slug' => 'gestionale-posso-chiudere-l-anno-con-fondi-non-rimborsati',
        'title' => 'Nel gestionale posso chiudere l\'anno fiscale se ci sono fondi non rimborsati?',
        'body' => <<<'MD'
Sì: con la regola dei fondi i fondi non rimborsati non fermano più la chiusura. Il saldo passa da solo all'anno dopo e lo vedi nella colonna «Inizio anno fiscale» della riga «di cui vincolato nei fondi», nella tabella Conti del rendiconto. Se la regola dei fondi è spenta, invece, l'anno non si chiude finché ci sono fondi da rimborsare. Vedi [Fondi per i rimborsi ai volontari](guida:gestionale-fondi-per-i-rimborsi-ai-volontari) e [Chiudere l'anno fiscale e leggere il rendiconto](guida:gestionale-chiudere-l-esercizio-e-leggere-il-rendiconto).
MD,
    ],
];
