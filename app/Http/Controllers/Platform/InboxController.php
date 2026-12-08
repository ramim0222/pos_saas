<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\ContactMessage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Messages from the website's contact form (B48). Replies go out from the
 * team's own mailbox; this keeps track of what has been seen and handled.
 */
class InboxController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'folder' => ['nullable', Rule::in(['inbox', 'unread', 'archived'])],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $folder = $filters['folder'] ?? 'inbox';
        $search = trim($filters['search'] ?? '');

        $messages = ContactMessage::query()
            ->when($folder === 'archived', fn ($q) => $q->whereNotNull('archived_at'), fn ($q) => $q->whereNull('archived_at'))
            ->when($folder === 'unread', fn ($q) => $q->whereNull('read_at'))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%")
                ->orWhere('store_name', 'like', "%{$search}%")
                ->orWhere('message', 'like', "%{$search}%")))
            ->latest('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (ContactMessage $m) => [
                'id' => $m->id,
                'name' => $m->name,
                'email' => $m->email,
                'store_name' => $m->store_name,
                'subject' => $m->subject,
                'message' => $m->message,
                'received' => $m->created_at->format('d M Y H:i'),
                'received_ago' => $m->created_at->diffForHumans(),
                'read' => $m->read_at !== null,
                'archived' => $m->archived_at !== null,
            ]);

        return Inertia::render('Platform/Inbox/Index', [
            'messages' => $messages,
            'filters' => ['folder' => $folder, 'search' => $search],
        ]);
    }

    public function read(ContactMessage $message): RedirectResponse
    {
        $message->forceFill(['read_at' => $message->read_at ?? now()])->save();

        return back();
    }

    public function unread(ContactMessage $message): RedirectResponse
    {
        $message->forceFill(['read_at' => null])->save();

        return back();
    }

    public function archive(ContactMessage $message): RedirectResponse
    {
        $message->forceFill(['read_at' => $message->read_at ?? now(), 'archived_at' => now()])->save();

        return back()->with('status', 'Message archived');
    }

    public function restore(ContactMessage $message): RedirectResponse
    {
        $message->forceFill(['archived_at' => null])->save();

        return back()->with('status', 'Message moved to the inbox');
    }
}
