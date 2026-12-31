<?php

namespace App\Http\Controllers;

use App\Support\HelpGuide;
use Illuminate\Http\Request;
use Illuminate\View\View;

class HelpController extends Controller
{
    public function __construct(private HelpGuide $guide) {}

    /**
     * Full user guide.
     */
    public function index(Request $request): View
    {
        $user = $request->user();

        return view('help.index', [
            'guide' => $this->guide,
            'categories' => $this->guide->groupedFor($user),
            'user' => $user,
        ]);
    }

    /**
     * Side panel content for the page the user opened help from, or for a chosen topic.
     */
    public function panel(Request $request): View
    {
        $validated = $request->validate([
            'route' => ['nullable', 'string', 'max:150'],
            'tab' => ['nullable', 'string', 'max:80'],
            'topic' => ['nullable', 'string', 'max:120'],
        ]);

        $user = $request->user();
        $topics = $this->guide->visibleTo($user);
        $matches = $this->guide->forContext($user, $validated['route'] ?? null, $validated['tab'] ?? null);

        $topic = isset($validated['topic'])
            ? $topics->get($validated['topic'])
            : $matches->first();

        abort_if(isset($validated['topic']) && $topic === null, 404);

        return view('help.partials.panel-content', [
            'guide' => $this->guide,
            'user' => $user,
            'topic' => $topic,
            'related' => $topic === null ? collect() : $matches->except($topic['slug']),
            'categories' => $this->guide->groupedFor($user),
        ]);
    }
}
