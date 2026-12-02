<?php
declare(strict_types=1);

namespace App\Web\Experience\Work;

use App\Web\Experience\Extension\Model\WebExtensionContext;
use App\Web\Experience\Extension\WebExtensionCatalog;
use App\Web\Experience\Shell\CoreCommandCatalog;
use App\Web\Experience\Shell\ShellBreadcrumb;
use App\Web\Experience\Shell\WorkspaceShellFactory;
use App\Web\Operations\OperationsSnapshot;
use App\Web\Operations\OperationStatus;
use Kernel\Tenant\Contract\TenantContextProviderInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Throwable;
use Twig\Environment;

/** Read-only operator work overview, not a task, notification or approval store. */
#[AsController]
final readonly class MyWorkController
{
    public function __construct(
        private TenantContextProviderInterface $tenants,
        private CoreCommandCatalog $commands,
        private WorkspaceShellFactory $shells,
        private WebExtensionCatalog $extensions,
        private OperationsSnapshot $operations,
        private Environment $twig,
    ) {}

    public function __invoke(): Response
    {
        $actor = $this->tenants->current();
        if ($actor === null) return new RedirectResponse('/auth/login');
        $context = new WebExtensionContext($actor->organizationId()->value(), $actor->role()->value(),
            'workspace', 'operations', 'my-work');
        if (!$this->commands->canOpenOperations($context)) return new Response('Forbidden', 403);
        $catalog = $this->extensions->forContext($context);
        $activity = $notifications = $approvals = [];
        $activityAvailable = $notificationsAvailable = $approvalsAvailable = true;
        try {
            foreach ($catalog->activity(20) as $item) {
                $activity[] = ['label'=>$item->label, 'status'=>$item->status,
                    'at'=>$item->occurredAt, 'path'=>self::destination($item->path)];
            }
        } catch (Throwable) { $activityAvailable = false; $activity = []; }
        try {
            foreach ($catalog->notifications(20) as $item) {
                // Do not copy raw provider errors or credential material into My Work.
                $notifications[] = ['label'=>$item->title, 'status'=>$item->severity,
                    'at'=>$item->occurredAt, 'path'=>self::destination($item->path)];
            }
        } catch (Throwable) { $notificationsAvailable = false; $notifications = []; }
        try {
            $snapshot = $this->operations->read($actor, null, '', 'approval', '', [], OperationStatus::WaitingApproval);
            $approvalsAvailable = $snapshot['unavailable'] === [];
            $approvals = array_slice($snapshot['rows'], 0, 10);
        } catch (Throwable) { $approvalsAvailable = false; }
        $nav = array_column($catalog->navigation(), 'path');
        return new Response($this->twig->render('experience/workspace/my_work.html.twig', [
            'shell'=>$this->shells->create($actor, $context, 'nav.my_work', [new ShellBreadcrumb('nav.my_work')]),
            'activity'=>$activity, 'activityAvailable'=>$activityAvailable,
            'notifications'=>$notifications, 'notificationsAvailable'=>$notificationsAvailable,
            'approvals'=>$approvals, 'approvalsAvailable'=>$approvalsAvailable,
            'salesToday'=>in_array('/sales/today', $nav, true),
            'salesInbox'=>in_array('/client-case/inbox', $nav, true),
        ]), 200, ['Cache-Control'=>'no-store, private', 'X-Robots-Tag'=>'noindex, nofollow']);
    }

    private static function destination(?string $path): ?string
    {
        if ($path === null || !str_starts_with($path, '/') || str_starts_with($path, '//')
            || str_contains($path, chr(92)) || preg_match('/[\x00-\x1f\x7f]/', $path)) return null;
        // A Turbo frame alone is not a workspace destination. Route the canonical
        // async reference to Operations, which independently rechecks its scope.
        if (str_starts_with($path, '/workspace/activity-center?operation=')) {
            $params = [];
            parse_str((string)parse_url($path, PHP_URL_QUERY), $params);
            $id = $params['operation'] ?? null;
            return is_string($id) && $id !== '' && strlen($id) <= 190
                ? '/workspace/operations?operation='.rawurlencode('async:'.$id) : null;
        }
        if (str_starts_with($path, '/workspace/activity-center')) return null;
        return $path;
    }
}
