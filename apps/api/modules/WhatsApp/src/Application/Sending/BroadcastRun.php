<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Sending;

use App\Support\Contacts\BlockedNumbers;
use App\Support\Messaging\PersonalLinks;
use App\Support\Queue\CampaignQueue;
use App\Support\Workspaces\WorkspaceStatus;
use InvalidArgumentException;
use Modules\WhatsApp\Application\CampaignHold;
use Modules\WhatsApp\Application\Contracts\WhatsAppProvider;
use Modules\WhatsApp\Application\Dispatcher\NumberPace;
use Modules\WhatsApp\Application\Jobs\DrainBroadcast;
use Modules\WhatsApp\Application\SendRate;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Throwable;

/**
 * One run of a drain job: sends a campaign's messages with many calls to WhatsApp on their way at once, at the number's own rate,
 * from one worker. A loop that never waits for an answer:
 *
 *  - **Begin** a tenth of a second's worth in one statement (BroadcastSends): they are this worker's, and never sent again if it dies. So a cancel, a
 *    pause or a kill meets no more than that beside the calls that are out.
 *  - **Call** each at its moment on the number's clock (SendRate::moments), while no more are open than the window: what the rate and WhatsApp's answer
 *    time need, and some more (window()).
 *  - **Write down** what came back, many in one transaction.
 *
 * It stops at once for a pause, a hold, a cancel (nothing is left to begin), its time, and when somebody else waits for the worker: what is begun and
 * not out goes back. Then it doesn't wait for the answers either: the calls stay open in this process (OpenCalls), and whoever is next there
 * writes them down (SettleOpenCalls). One object per run.
 *
 * @phpstan-import-type Send from BroadcastSends
 * @phpstan-import-type Outcome from BroadcastSends
 */
final class BroadcastRun
{
    /** The fewest calls a window has, and what it is before WhatsApp's answer time is known: eight failures in a row hold the number. */
    private const int FEWEST = 8;

    /** Of what the rate and the answer time need: some answers take longer than the others. */
    private const float SPARE = 1.5;

    /** Sends begun by one statement at most: a tenth of a second of a raised number's rate. */
    private const int MOST_BEGUN = 100;

    /** When the number's next moment is further away others keep it busy: this run books nothing, and a customer's reply still comes soon. */
    private const float AHEAD_SECONDS = 0.25;

    /** A moment missed by more is lost: made up for, the number would go too fast. */
    private const float LATE_SECONDS = 0.04;

    /** What is begun is called by then, or goes back: a cancel must not meet it later. */
    private const float BEGUN_SECONDS = 0.5;

    /** Outcomes wait this long for each other. */
    private const float LINGER_SECONDS = 0.1;

    /** How often it looks at the number's pauses, and at who waits for the worker. */
    private const float LOOK_SECONDS = 0.05;

    /** What is begun is still called when somebody waits: less than handing it back costs, and the number's moments aren't lost. */
    private const float LAST_CALLS_SECONDS = 0.2;

    /** What the last requests get to go out before the worker does something else. */
    private const float LEAVE_SECONDS = 0.25;

    /** How often it writes down what other campaigns' runs left open here. */
    private const float OTHERS_SECONDS = 0.5;

    /** @var list<Send> begun, not called yet */
    private array $begun = [];

    private float $begunAt = 0.0;

    /** @var list<float> the moments booked for them */
    private array $moments = [];

    private float $lastMoment = 0.0;

    private float $bookAgain = 0.0;

    /** @var list<Outcome> not written yet */
    private array $outcomes = [];

    private float $firstOutcome = 0.0;

    private int $called = 0;

    /** May there be free sends? */
    private bool $more = true;

    /** Its time is up, or somebody waits for the worker. */
    private bool $over = false;

    /** Seconds the number is paused or held; once it is, this run calls nobody any more. */
    private int $paused = 0;

    private int $failures = 0;

    /** It ends with an exception (Redis or PostgreSQL is away): nobody knows whether this worker goes on. */
    private bool $broke = false;

    /** @var array{number: float, worker: float, others: float} */
    private array $looked = ['number' => 0.0, 'worker' => 0.0, 'others' => 0.0];

    private readonly int $perSecond;

    private readonly int $started;

    private readonly ?PersonalLinks $personal;

    public function __construct(
        private readonly WhatsAppNumber $number,
        private readonly WhatsAppProvider $provider,
        private readonly CampaignRef $campaign,
        private readonly float $budget,
        private readonly OpenCalls $calls,
        private readonly BroadcastSends $sends,
        private readonly SettleOpenCalls $settle,
        private readonly CampaignQueue $queue,
        private readonly BlockedNumbers $blocked,
    ) {
        $this->perSecond = NumberPace::perSecond($number);
        $this->started = hrtime(true);
        // personal tracked links (#128): only a campaign whose components carry a marker pays for it
        $this->personal = str_contains((string) json_encode($campaign->template->components), PersonalLinks::MARKER) ? app(PersonalLinks::class) : null;
    }

    /** @param float $budget seconds after which it calls nobody any more */
    public static function of(WhatsAppNumber $number, WhatsAppProvider $provider, string $broadcastId, TemplateMessage $template, float $budget): self
    {
        $campaign = new CampaignRef((string) $number->workspace_id, $number->id, $broadcastId, $template, $number->provider->value);

        return app()->makeWith(self::class, ['number' => $number, 'provider' => $provider, 'campaign' => $campaign, 'budget' => $budget]);
    }

    /** @return int|null seconds until somebody has to go on (0: at once), or null: nothing of the campaign waits */
    public function run(): ?int
    {
        $id = $this->campaign->broadcastId;
        $this->sends->failInDoubt($id);

        try {
            while (! $this->turnOver()) {
                if (! $this->isPaused() && ($this->more || $this->begun !== [])) {
                    $this->begin();
                    $this->call();
                } elseif ($this->begun !== []) {
                    $this->handBack();
                } elseif ($this->calls->open($id) === 0) {
                    break;
                }
                $this->wait();
            }
            // its time isn't up, somebody waits
            for ($until = min(self::now() + self::LAST_CALLS_SECONDS, $this->started / 1e9 + $this->budget); $this->begun !== [] && self::now() < $until && ! $this->isPaused();) {
                $this->call();
                $this->wait();
            }
        } catch (Throwable $e) {
            $this->broke = true;

            throw $e;
        } finally {
            $this->leave();
        }

        return match (true) {
            $this->paused > 0 => $this->paused + 1, // whole seconds: never within the one before
            $this->over && $this->more => 0,
            // what others hold, or waits for its next try, has nobody else to come back for it
            default => $this->sends->nextIn($id),
        };
    }

    /** For the next moment or an answer, a few milliseconds at most. */
    private function wait(): void
    {
        $this->calls->tick($this->begun === [] || $this->moments === [] ? 1.0 : $this->moments[0] - self::now());
        $this->collect();
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }

    /** Whoever calls, calls at least one: a run costs more than a message. */
    private function turnOver(): bool
    {
        $now = self::now();
        $ran = $now - $this->started / 1e9;
        if ($this->called === 0 && ($this->more || $this->begun !== []) && $ran < CampaignQueue::SLICE_SECONDS) {
            return false;
        }
        if ($ran >= $this->budget || $now - $this->looked['worker'] >= self::LOOK_SECONDS) {
            $this->looked['worker'] = $now;
            $this->over = $this->queue->turnOver($this->started, $this->budget);
        }

        return $this->over;
    }

    private function isPaused(): bool
    {
        if ($this->paused === 0 && self::now() - $this->looked['number'] >= self::LOOK_SECONDS) {
            $this->looked['number'] = self::now();
            $this->paused = max(SendRate::throttledFor($this->number->id), CampaignHold::secondsFor($this->number->id));
            $this->failures = CampaignHold::failures($this->number->id);
        }

        return $this->paused > 0;
    }

    /** How many calls may be open: enough for the number's rate at the time WhatsApp takes to answer, fewer while it fails. */
    private function window(): int
    {
        $seconds = $this->calls->answerSeconds($this->campaign->provider) ?? 0.0;

        return min(OpenCalls::MOST, max(self::FEWEST, (int) ceil($this->perSecond * $seconds * self::SPARE)), CampaignHold::callsAfter($this->failures));
    }

    private function begin(): void
    {
        $window = $this->window();
        $open = $this->calls->open($this->campaign->broadcastId);
        $step = min(self::MOST_BEGUN, (int) ceil($this->perSecond / 10));
        // while half of the last ones are still to be called: their moments don't pass while the database works
        if (! $this->more || count($this->begun) > intdiv(min($step, $window), 2)) {
            return;
        }
        $room = min($step, $window - $open, OpenCalls::MOST - $this->calls->open());
        // one costs the database as much as ten: with some room only
        if ($room < 1 || ($open > 0 && $room < min($step, intdiv($window, 4)))) {
            return;
        }
        if (WorkspaceStatus::suspended($this->campaign->workspaceId)) {
            $this->more = false;

            return;
        }
        if (! $this->book($room)) {
            return;
        }
        $sends = $this->sends->begin($this->campaign->broadcastId, $this->number->id, $room);
        $this->begunAt = self::now();
        $this->more = count($sends) === $room;

        array_push($this->begun, ...$sends);

        // a customer blocked (#72) after the campaign was queued gets nothing: one query for all
        $blocked = $sends === [] ? [] : array_flip($this->blocked->blockedAmong(array_map(fn (object $s): string => $s->contact_phone, $sends)));
        if ($blocked !== []) {
            foreach (array_filter($this->begun, fn (object $s): bool => isset($blocked[$s->contact_phone])) as $send) {
                $this->add(['send' => $send, 'result' => 'failed', 'error' => DrainBroadcast::BLOCKED]);
            }
            $this->begun = array_values(array_filter($this->begun, fn (object $s): bool => ! isset($blocked[$s->contact_phone])));
        }
    }

    /** Books the number's next moments for $count calls; false: not now. */
    private function book(int $count): bool
    {
        if (self::now() < $this->bookAgain) {
            return false;
        }
        $asked = self::now();
        $given = SendRate::moments($this->number, $count, self::AHEAD_SECONDS);
        if ($given['cooling'] > 0) {
            $this->paused = $given['cooling'];

            return false;
        }
        if ($given['wait'] > self::AHEAD_SECONDS) {
            $this->bookAgain = self::now() + min(self::LOOK_SECONDS, $given['wait'] - self::AHEAD_SECONDS);

            return false;
        }
        // on a busy machine one answer of the clock's comes later than the next: the batches still keep their distance
        $first = max($asked + $given['wait'], $this->lastMoment + $given['gap']);
        $this->lastMoment = $first + ($count - 1) * $given['gap'];
        array_push($this->moments, ...array_map(fn (int $i): float => $first + $i * $given['gap'], range(0, $count - 1)));

        return true;
    }

    private function call(): void
    {
        if (self::now() - $this->begunAt > self::BEGUN_SECONDS) {
            $this->handBack();
        }
        // several may be due at once, and its time may end between two of them
        while ($this->begun !== [] && $this->calls->open($this->campaign->broadcastId) < $this->window() && ($this->called === 0 || self::now() - $this->started / 1e9 < $this->budget)) {
            while ($this->moments !== [] && self::now() - $this->moments[0] > self::LATE_SECONDS) {
                array_shift($this->moments);
            }
            if (($this->moments === [] && ! $this->book(count($this->begun))) || $this->moments[0] > self::now()) {
                break;
            }
            array_shift($this->moments);
            $this->start($this->begun[0]);
            array_shift($this->begun); // when starting it threw, it is still here and goes back
            $this->called++;
            if ($this->calls->open($this->campaign->broadcastId) === 0) {
                break; // answered already (a provider that sends one by one): what it says counts for the next one
            }
        }
    }

    /** @param Send $send */
    private function start(object $send): void
    {
        $template = $this->campaign->template;
        try {
            $to = PhoneNumber::fromString($send->contact_phone);
        } catch (InvalidArgumentException) {
            $this->add(['send' => $send, 'result' => 'failed', 'error' => ['message' => 'Not a phone number.', 'retryable' => false, 'http_status' => null, 'code' => null]]);

            return;
        }
        $this->calls->start($this->provider, $this->campaign, $send, $to, $this->personal === null ? $template
            : new TemplateMessage($template->name, $template->language, $this->personal->personalise($template->components, $send->contact_phone)));
    }

    /** Reads the answers that came, and writes the outcomes down when enough are there or they have waited long enough. */
    private function collect(bool $all = false): void
    {
        $id = $this->campaign->broadcastId;
        foreach ($answered = $this->calls->take(only: $id) as $call) {
            $this->add($outcome = Answers::read($call));
            if ($outcome['result'] !== 'sent') {
                $this->looked['number'] = 0.0; // it may have paused the number: before the next call
            }
        }
        try {
            Answers::tell($answered);
        } finally { // without Redis too: only this process knows the outcomes
            $this->write($all);
        }
        if (self::now() - $this->looked['others'] >= self::OTHERS_SECONDS) {
            $this->looked['others'] = self::now();
            $this->settle->settle(except: $id);
        }
    }

    private function write(bool $all): void
    {
        $id = $this->campaign->broadcastId;
        $now = self::now();
        if ($this->outcomes !== [] && ($all || count($this->outcomes) >= self::MOST_BEGUN || $now - $this->firstOutcome >= self::LINGER_SECONDS || $this->calls->open($id) === 0)) {
            $outcomes = $this->outcomes;
            $this->outcomes = [];
            $this->sends->finish($id, $outcomes);
        }
    }

    /** @param Outcome $outcome */
    private function add(array $outcome): void
    {
        if ($this->outcomes === []) {
            $this->firstOutcome = self::now();
        }
        $this->outcomes[] = $outcome;
    }

    private function handBack(): void
    {
        $sends = $this->begun;
        $this->begun = $this->moments = [];
        $this->more = $this->more || $sends !== [];
        $this->sends->release($sends);
    }

    /**
     * The end, whatever it is, a fault too. In a worker the calls stay open and somebody else writes them down (SettleOpenCalls), once their
     * requests are out: curl does nothing while the worker does something else. Elsewhere nobody would, nor in a worker that may not go on: it waits.
     */
    private function leave(): void
    {
        $id = $this->campaign->broadcastId;
        try {
            $this->handBack();
            if ($this->queue->inWorker() && ! $this->broke) {
                for ($until = self::now() + self::LEAVE_SECONDS; ! $this->calls->allLeft($id) && self::now() < $until;) {
                    $this->calls->tick(1.0);
                }
                $unsent = $this->calls->dropUnsent($id);
                $this->more = $this->more || $unsent !== [];
                $this->sends->release($unsent);
            } else {
                while ($this->calls->open($id) > 0) {
                    $this->calls->tick(1.0);
                }
            }
        } finally {
            $this->collect(all: true);
        }
    }
}
