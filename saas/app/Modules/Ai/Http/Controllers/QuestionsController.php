<?php

declare(strict_types=1);

namespace App\Modules\Ai\Http\Controllers;

use App\Modules\Ai\Contracts\AiError;
use App\Modules\Ai\Contracts\Metric;
use App\Modules\Ai\Contracts\TextGeneration;
use App\Modules\Ai\Questions\DataQuestions;
use App\Modules\Ai\Questions\MetricCatalog;
use App\Modules\Core\Contracts\CurrentOperator;
use App\Modules\Core\Contracts\Input;
use App\Modules\Core\Contracts\Operator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Domande sui dati: la domanda, la risposta (numeri del gestionale) e la cronologia dell'operatore. */
final readonly class QuestionsController
{
    public function __construct(private DataQuestions $questions, private MetricCatalog $catalog, private CurrentOperator $current, private TextGeneration $ai) {}

    public function index(): Response
    {
        $operator = $this->operator();
        $examples = array_values(array_map(static fn (Metric $m): string => $m->label(), $this->catalog->forOperator($operator)));

        return Inertia::render('Ai/Domande', [
            'history' => $this->questions->history($operator),
            'topics' => $examples,
            'ready' => $this->ai->available(),
            'maxLength' => DataQuestions::MAX_LENGTH,
            'keepDays' => self::keepDays(),
        ]);
    }

    public function ask(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['question' => ['required', 'string', 'max:'.DataQuestions::MAX_LENGTH]]));
        try {
            $this->questions->ask($this->operator(), Input::string($data, 'question'));
        } catch (AiError $e) {
            return back()->withErrors(['question' => $e->getMessage()])->withInput();
        }

        return back();
    }

    public function destroy(string $question): RedirectResponse
    {
        $this->questions->delete($this->operator(), $question);

        return back()->with('status', 'Domanda cancellata.');
    }

    public function clear(): RedirectResponse
    {
        $this->questions->clear($this->operator());

        return back()->with('status', 'Cronologia cancellata.');
    }

    public static function keepDays(): int
    {
        $days = config('saas.ai_questions.keep_days', 90);

        return is_int($days) ? max(1, $days) : 90;
    }

    private function operator(): Operator
    {
        return $this->current->get() ?? abort(403);
    }
}
