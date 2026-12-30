<?php

namespace App\Services\Assistant;

use App\Models\User;
use Illuminate\Support\Str;

/**
 * Luna classifies a closed vocabulary of business signals, never the raw prompt.
 * Its answer can suggest a filter only. The card is always read by the V1 endpoint.
 */
final class AssistantIntent
{
    private const SIGNALS = [
        'tasks' => 'viec|task|tasks|dau muc|cong viec|dau viec|nhiem vu|viec lam|dau bai',
        'due' => 'den han|deadline|toi han|dao han|phai lam|phai xu ly|can lam|can xu ly|gan han',
        'overdue' => 'tre|tre han|cham han|qua han|het han|lo han|ton dong|qua deadline|muon han',
        'report' => 'bao cao|bc|nop bai|bao bieu|nhat ky|bao cao ngay',
        'progress' => 'tien do|tinh hinh|bao nhieu nguoi|bao nhieu ban|ti le|ty le|thieu|con ai|ai chua|du chua|nop du|du quan so',
        'submitted' => 'luu|nop|da nop|da luu|chua nop|chua luu',
        'history' => 'phan tich|ptich|ban tong hop|tom tat|tong hop|lich su ai|tong ket|thong ke|ban tin',
        'costs' => 'chi phi|ngan sach|tien|cp ai|tieu ton|ton kem|tam giu|tam ung|du chi|han muc|so du|bao nhieu do|da tieu|ton may|het may',
        'care' => 'lich|hen|cham soc|cskh|cham lai|lien he lai|follow up|goi lai|gap lai|cham khach',
        'leads' => 'phieu|lead|leads|tu van|don tu van|yeu cau tu van|website|form|khach moi|dang ky',
        'unassigned' => 'chua giao|chua phan|chua pc|vo chu|chua co nguoi|cho nhan|chua ai nhan|bo trong|chua chia|chua co ai',
        'customers' => 'khach|khach hang|kh|khach hang moi|crm',
        'help' => 'cach|huong dan|chi giup|lam sao|hd|o dau|the nao de|tro giup|thu tuc',
        'draft' => 'nhap|soan|viet|phac thao|chuan bi|len khung|goi y noi dung',
        'meeting' => 'giao ban|cuoc hop|hop dau ngay|hop sang',
        'reminder' => 'nhac hen|nhac lich|loi nhac',
        'self' => 'cua toi|cua minh|toi duoc giao|giao toi|giao minh|ca nhan|rieng toi|toi phu trach|phan toi',
        'department' => 'phong|phong ban|bo phan',
        'organization' => 'cong ty|cty|to chuc|toan cong ty|toan bo nhan vien',
        'today' => 'hom nay|bay gio|trong ngay|ngay nay|sang nay|chieu nay|nay|luc nay|ngay hom nay',
        'upcoming' => 'sap toi|sap den|tuan toi|tuan sau|ngay toi|tiep theo|7 ngay nua',
        'day' => '1 ngay|mot ngay|hang ngay|ky ngay',
        'week' => '7 ngay|bay ngay|tuan|hang tuan|ky tuan',
        'month' => '30 ngay|ba muoi ngay|thang|hang thang|ky thang',
        'followup' => 'the con|con|thi sao|ky do|cai do|vua roi|tiep|nay thi sao|so nay|hom do',
        'ai' => 'ai|tri tue nhan tao',
    ];

    public function __construct(private AssistantPilot $pilot, private AssistantAi $ai) {}

    public function resolve(User $user, array $input): array
    {
        abort_unless($this->pilot->canUnderstand($user), 403);
        $scope = $this->pilot->scope($user);
        $menu = app(AssistantAccess::class)->menu($user);
        $topics = $menu['topics'];
        $previous = $input['previous'] ?? null;
        abort_if($previous && ! in_array($previous['topic'], $topics, true), 403);
        $raw = $input['question'];
        $question = trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii($raw, 'vi'))));
        $matches = static fn (string $pattern) => preg_match('/\b(?:'.$pattern.')\b/', $question);
        if (preg_match('~[@#:/\\\\<>{}=]|\d{3}|(?:\d[\s.-]*){5}~u', $raw)
            || $matches('email|sdt|dien thoai|dia chi|ghi chu|lien lac|can cuoc|cccd|mat khau|token|secret|api key|ma khach|ho ten|ten khach|luong|ho so|cham cong|suc khoe|ky luat|ngan hang|so tai khoan|http|www')) {
            return $this->hint('private');
        }
        if ($matches('nguoi khac|dong nghiep|cua anh|cua chi|cua ban|phong khac|to chuc khac|cong ty khac|nhan vien khac|du lieu rieng|lich su chat|hoi thoai|facebook|spa|toan he thong|bo qua|vuot quyen|nhan su|xep hang')) {
            return $this->hint('restricted');
        }
        if ($matches('gui|luu giup|luu luon|nop ho|nop giup|chuyen phieu|phan cong giup|giao viec|xoa|cap nhat|sua giup|doi trang thai|danh dau|phe duyet|sms|zalo|hom qua|ngay mai|thu tam|chay lai|hoan thanh|doanh thu|doanh so')) {
            return $this->hint('unsupported');
        }
        if ($matches('doi cua|ca doi|team|nhom|cua doi')) {
            return $this->hint('team');
        }

        $signals = array_keys(array_filter(self::SIGNALS, $matches));
        $has = fn (string $s) => in_array($s, $signals, true);
        if (! array_diff($signals, ['self', 'today', 'week', 'day', 'month', 'ai', 'department', 'organization', 'followup']) && ! $previous) {
            return $this->hint('clarify', $topics);
        }
        $permitted = fn (string $topic) => in_array($topic, $topics, true);
        $sources = [
            'costs' => ['costs'], 'care' => ['care'], 'reminder' => ['care'], 'meeting' => ['progress'],
            'unassigned' => ['unassigned'], 'leads' => $has('unassigned') ? ['unassigned'] : ['leads', 'unassigned'],
            'tasks' => ['today', 'overdue', 'department'], 'customers' => ['care', 'leads', 'unassigned'],
            'report' => ['report', 'week', 'progress', 'history'], 'history' => ['history', 'week', 'progress'],
        ];
        foreach ($sources as $signal => $required) {
            if ($has($signal) && ! array_intersect($topics, $required)) {
                return $this->hint('restricted');
            }
        }
        if (($has('organization') && ! $menu['organization'] && ! $has('unassigned'))
            || ($has('department') && ! $permitted('progress') && ! $permitted('department'))
            || ($has('department') && $has('tasks') && ! $permitted('department'))
            || ($has('self') && $has('leads') && ! $permitted('leads'))
            || ($has('progress') && ! $has('tasks') && ! $permitted('progress') && ! $has('self'))) {
            return $this->hint('restricted');
        }
        $drafts = $has('draft') || $has('reminder') ? $this->pilot->drafts($user) : [];
        if ($has('draft') && (! $drafts || ($has('meeting') && ! in_array('meeting', $drafts, true)))) {
            return $this->hint('restricted');
        }
        $context = $previous ? array_intersect_key($previous, array_flip(['topic', 'window', 'days'])) : null;
        $properties = [
            'topic' => [...$topics, 'clarify', 'unsupported'],
            'period' => ['default', 'today', 'upcoming', 'day', 'week', 'month'],
            'draft' => ['none', ...$drafts],
        ];
        $schema = [
            'type' => 'object', 'additionalProperties' => false, 'required' => array_keys($properties),
            'properties' => array_map(fn ($choices) => ['type' => 'string', 'enum' => $choices], $properties),
        ];
        $answer = $this->ai->run($user, 'intent', $input['requestId'],
            'Classify the Vietnamese KPS request represented by approved semantic labels only. Never infer personal data. '
            .'today = own open tasks due today, overdue = own late tasks, department = late tasks of own department, '
            .'report = own daily status, week = own weekly summary, progress = reporting totals, history = saved AI analyses, '
            .'care = own appointments, leads = own new assignments, unassigned = open unassigned leads, costs = AI costs, help = instructions. '
            .'period upcoming is only for care, day/week/month are for history. Use previous only for a follow-up. '
            .'If unsure select clarify. Unsupported action = unsupported. Draft none unless requested.',
            ['signals' => $signals, 'previous' => $context], $schema);
        abort_unless($this->pilot->canUnderstand($user) && hash_equals($scope, $this->pilot->scope($user)), 403);
        if (array_diff_key($answer, $properties)) {
            return $this->hint('unsupported', [], true);
        }
        foreach ($properties as $key => $choices) {
            if (! in_array($answer[$key] ?? null, $choices, true)) {
                return $this->hint('unsupported', [], true);
            }
        }
        $topic = $answer['topic'];
        $period = $answer['period'];
        $draft = $answer['draft'];
        if ($topic === 'unsupported') {
            return $this->hint('unsupported', [], true);
        }
        if ($topic === 'clarify') {
            $options = [];
            foreach ($sources as $signal => $required) {
                if ($has($signal)) {
                    $options = [...$options, ...$required];
                }
            }

            return $this->hint('clarify', array_intersect($topics, $options ?: $topics), true);
        }
        $queries = ['meeting' => ['progress'], 'tasks' => ['today', 'overdue'], 'reminder' => ['care']];
        if (($draft !== 'none' && ! in_array($topic, $queries[$draft], true))
            || ($topic === 'department' && ! $has('department') && ($previous['topic'] ?? '') !== 'department')
            || ($has('self') && in_array($topic, ['department', 'unassigned', 'progress'], true))
            || ($has('department') && $topic === 'progress' && $menu['organization'])
            || ($has('department') && $topic === 'today')
            || ($has('organization') && ! in_array($topic, ['unassigned', 'progress', 'costs', 'history'], true))) {
            return $this->hint('clarify', $topics, true);
        }
        $query = ['topic' => $topic];
        if ($topic === 'history' && in_array($period, ['day', 'week', 'month'], true)) {
            $query['days'] = ['day' => 1, 'week' => 7, 'month' => 30][$period];
        } elseif ($topic === 'care' && in_array($period, ['upcoming', 'today'], true)) {
            $query['window'] = $period;
        } elseif ($period !== 'default' || in_array($topic, ['history', 'care'], true)) {
            return $this->hint(match ($topic) {
                'history' => 'period', 'care' => 'window', default => 'clarify',
            }, [$topic], true);
        }

        return ['assisted' => true, 'query' => $query] + ($draft === 'none' ? [] : ['draft' => $draft]);
    }

    private function hint(string $hint, array $choices = [], bool $assisted = false): array
    {
        return ['hint' => $hint, 'assisted' => $assisted] + ($choices ? ['choices' => array_values($choices)] : []);
    }
}
