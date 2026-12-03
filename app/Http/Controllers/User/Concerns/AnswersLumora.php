<?php

namespace App\Http\Controllers\User\Concerns;

use App\Services\Lumora\LumoraContactGate;
use App\Services\Lumora\LumoraException;
use Illuminate\Http\JsonResponse;
use Illuminate\Session\NullSessionHandler;

trait AnswersLumora
{
    /**
     * يفتح البوابة ثم ينفّذ $work.
     *
     * كل رد فيه state: الواجهة تعامل أي رد بدونه على أنه «غير متاح».
     */
    protected function answer(string $uuid, callable $work): JsonResponse
    {
        $gate = LumoraContactGate::open($uuid, auth()->user());

        // طلب بطيء بدأ قبل تبديل المنشأة كان سيعيد حفظ الجلسة القديمة بعده.
        // هنا لا في middleware: إخراج الجهاز القديم يكتب الجلسة قبلنا.
        session()->setHandler(new NullSessionHandler());

        if ($gate->refusal !== null) {
            return $this->json(['state' => $gate->refusal]);
        }

        try {
            return $this->json($work($gate));
        } catch (LumoraException $e) {
            return $this->json(['state' => $e->state, 'code' => $e->apiCode]);
        }
    }

    protected function json(array $payload): JsonResponse
    {
        return response()->json($payload)->header('Cache-Control', 'no-store, private');
    }
}
