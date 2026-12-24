<?php

require_once __DIR__ . '/BaseCommand.php';
require_once __DIR__ . '/../state/StateMachine.php';
require_once __DIR__ . '/../validation/Trigger.php';
require_once __DIR__ . '/../rack/ServerRelocation.php';

/**
 * TransitionStatusCommand — the command-layer strangler over
 * ServerBuilder::finalizeConfiguration() (was 3625-3738+). Originally scoped
 * narrowly to transitions whose StateMachine edge requires full validation
 * (only 'finalized', matching legacy's own always-validate-before-finalize
 * behavior); since 2026-08-26 it serves any edge, evaluating under the trigger
 * that edge's requires_validation column asks for — see trigger().
 *
 * PD-6 (documented interpretation): the pack's "requires_validation=full ⇒
 * evaluate(FINALIZE)" reads as a CONDITIONAL evaluate. BaseCommand::execute()
 * is final and ALWAYS evaluates via trigger() (U-C.1's own fixed skeleton —
 * a "maybe validate" branch would need every command to carry that logic,
 * not just this one). That conditional now lives in trigger(), which
 * reads requires_validation off the edge inside the lock:
 * FINALIZE for a 'full' edge, the ruleless Trigger::TRANSITION otherwise.
 * Finalize's own edge carries 'full' (U-SM.2's transition table design —
 * there is no "finalize without full validation" edge), so finalize behaves
 * exactly as before. This replaces the older note here telling a future unit
 * NOT to reuse this class for a lighter draft->building transition: two callers
 * did reuse it, and making the trigger edge-driven is what makes that correct.
 *
 * SYSTEM-AUTHORIZED MODE (2026-08-26). An approved Request performs its work
 * through this command with $systemAuthorized = true. That skips the ACL half
 * of assertConfigTransition and nothing else: the edge must still exist, the
 * lock is still held, validation still runs. The requester never gains
 * server.edit -- there is no permission to gain, because no person is acting.
 * Without it the whole action was impossible: the submit-time preflight builds
 * commands with actor 0, so `draft -> building` was refused as "missing
 * permission 'server.edit'" for every requester including a super admin, and an
 * approval would then have been refused a second time under the requester's own
 * id.
 *
 * assertConfigTransition (legality + permission) runs in buildTarget(), the
 * SAME lock finalizeConfiguration()'s legacy call already held — this
 * closes audit V-1 structurally (the check can no longer race a concurrent
 * mutation the way an unlocked pre-check could) rather than by convention.
 *
 * apply(): StateMachine::applyConfigTransition() (status_v2 + mapped legacy
 * int + revision/event bump, atomically) + the separate `notes` column
 * write (StateMachine deliberately doesn't know about it) + inventory
 * allocated->installed promotions for every live component still sitting at
 * status_v2='allocated' (the state-machine vocabulary's "reserved but not
 * yet running" value) now that the config itself is finalized.
 *
 * Retiring a real server takes it out of its rack and returns everything in it
 * to stock, the box included, in the same transaction. A serial number the server
 * shares with its box stays with the box, so a new server can be built on it.
 * A virtual build holds no units and keeps its design.
 */
final class TransitionStatusCommand extends BaseCommand
{
    /** @var string one of StatusMap::CONFIG_V2_TO_LEGACY's keys */
    private $toStatus;
    /** @var string */
    private $notes;
    /** @var int */
    private $userId;
    /** @var bool the caller is an approved Request, not a person — see the class note */
    private $systemAuthorized;
    /**
     * @var bool which trigger to evaluate under, read from the edge in
     * buildTarget(). Null until then, and trigger() treats null as FINALIZE:
     * trigger() cannot run before buildTarget() in either execute() or
     * dryRun(), and if that ever changes the wrong answer must be the strict
     * one.
     */
    private $requiresFullValidation = null;
    /** @var bool read from the locked row in buildTarget() */
    private $isVirtual = false;

    public function __construct(PDO $pdo, string $configUuid, string $toStatus, string $notes, int $userId, ?int $expectedRevision = null, bool $systemAuthorized = false)
    {
        parent::__construct($pdo, $configUuid, $userId, $expectedRevision);
        $this->toStatus = $toStatus;
        $this->notes = $notes;
        $this->userId = $userId;
        $this->systemAuthorized = $systemAuthorized;
    }

    /**
     * The trigger the EDGE asks for, not a fixed one.
     *
     * Was hardcoded to FINALIZE, which was correct while this command was only
     * ever used for validated -> finalized (the docblock above says so, and
     * says a lighter transition must not reuse the class as-is). It then
     * acquired two generic callers -- server-transition-status and the
     * server.config.transition Request action -- and the hardcoding became a
     * live bug: FINALIZE subsumes every VALIDATE rule (ValidationEngine F-26),
     * so draft -> building ran the full deployability suite and a draft with no
     * CPU yet was refused entry to the state where a CPU gets added.
     *
     * requires_validation is exactly the column that answers this, per edge, and
     * finalize's own edge carries 'full' -- so finalize is untouched.
     */
    protected function trigger(): string
    {
        return ($this->requiresFullValidation === false) ? Trigger::TRANSITION : Trigger::FINALIZE;
    }

    /**
     * A transition is not a content change, so StateGuard's "is this config
     * currently mutable" rule does not apply to it -- see BaseCommand::
     * guardsMutation(). Without this override every state outside
     * {draft, building, maintenance} was terminal: finalized -> building (the
     * un-finalize edge) and validated -> finalized among others were refused
     * with 'config_immutable' before assertConfigTransition() below ever ran.
     *
     * This is not an ungating. buildTarget() asserts the edge and the actor's
     * permission under the SAME lock, and a 'full' edge still runs the whole
     * FINALIZE suite through trigger().
     */
    protected function guardsMutation(): bool
    {
        return false;
    }

    /**
     * The lifecycle states a VIRTUAL configuration may legitimately reach. [F-08]
     *
     * A virtual build is a design. It can be drafted, worked on, validated
     * against the specs, and eventually abandoned — every one of those is a
     * statement about a document. The three that are missing are statements
     * about MATTER: `finalized` means the build is settled and its units are
     * installed (apply() below promotes allocated -> installed on exactly that
     * edge), `deployed` means it is running in a rack, and `maintenance` means
     * someone is standing at it. A virtual config reserves no physical unit, so
     * it can satisfy every specification rule the FINALIZE suite runs and still
     * be backed by nothing.
     *
     * `handleFinalize` has always refused virtual builds, but it is one route of
     * three: `server-transition-status` and the `server.config.transition`
     * Request action both reach this command without passing it. The rule
     * belongs here, against the locked row, so all three agree.
     */
    const VIRTUAL_ALLOWED_STATES = ['draft', 'building', 'validating', 'validated', 'retired'];

    protected function buildTarget(TargetState $current, array $lockedRow): TargetState
    {
        $this->isVirtual = !empty($lockedRow['is_virtual']);

        // Read from the LOCKED row, not from a second query that could disagree
        // with the row this transition is about to write. [F-08]
        if (!empty($lockedRow['is_virtual'])
            && !in_array($this->toStatus, self::VIRTUAL_ALLOWED_STATES, true)) {
            throw new CommandFailed(
                'virtual_config_prohibited',
                "A virtual configuration cannot become '{$this->toStatus}' — that state means real hardware is "
                . 'installed, and this build reserves none. Create a real server and add the parts there.',
                409
            );
        }

        $transitionCheck = StateMachine::assertConfigTransition(
            $this->pdo,
            $this->configUuid,
            $this->toStatus,
            $this->userId,
            $this->systemAuthorized
        );
        if (!$transitionCheck['allowed']) {
            throw new CommandFailed('transition_denied', $transitionCheck['reason'], 409);
        }
        $this->requiresFullValidation = (bool)$transitionCheck['requires_validation'];

        // Identity transform: finalize adds/removes nothing. ValidationEngine
        // evaluates this SAME $current under Trigger::FINALIZE via
        // BaseCommand::execute()'s own generic step, inside the same lock
        // assertConfigTransition just ran under (closes V-1).
        return $current;
    }

    private function takeOutOfUse(PDO $pdo): void
    {
        $racked = $pdo->prepare('SELECT 1 FROM rack_servers WHERE config_uuid = ?');
        $racked->execute([$this->configUuid]);
        if ($racked->fetchColumn()) {
            $out = ServerRelocation::unrack($pdo, $this->configUuid, ['user_id' => $this->actor, 'reason' => 'Server retired']);
            if (!$out['success']) {
                throw new CommandFailed('unrack_failed', $out['message'], $out['code']);
            }
        }

        // Before the parts go: this reads which box is still in the server.
        $pdo->prepare('UPDATE server_configurations
                          SET platform_uuid = NULL, platform_version_uuid = NULL, platform_name = NULL,
                              serial_number = CASE WHEN serial_number IN
                                  (SELECT SerialNumber FROM serverplatforminventory WHERE ServerUUID = ?)
                                  THEN NULL ELSE serial_number END
                        WHERE config_uuid = ?')->execute([$this->configUuid, $this->configUuid]);
        (new ServerBuilder($pdo))->clearConfigurationComponents(
            $this->configUuid, $this->actor, 'Returned to stock when the server was retired');
    }

    protected function apply(PDO $pdo, TargetState $target): void
    {
        StateMachine::applyConfigTransition($pdo, $this->configUuid, $this->toStatus, $this->actor);

        // Only when the caller actually supplied a note. This was an
        // unconditional write while finalize was the sole caller and always
        // passed one; now that any edge can reach here, an empty note means
        // "say nothing", not "erase what the server's notes column says".
        if ($this->notes !== '') {
            $stmt = $pdo->prepare('UPDATE server_configurations SET notes = ? WHERE config_uuid = ?');
            $stmt->execute([$this->notes, $this->configUuid]);
        }

        if ($this->toStatus === 'retired' && !$this->isVirtual) {
            $this->takeOutOfUse($pdo);
            return;
        }

        // Finalizing is what makes a reserved unit installed. A lighter edge
        // (draft -> building, finalized -> deployed) must not promote anything:
        // before this command served those edges the loop could only ever run
        // under 'finalized', and its own comment below says so.
        if ($this->toStatus !== 'finalized') {
            return;
        }

        foreach ($target->components() as $c) {
            if (($c['status_v2'] ?? null) === 'allocated' && $c['inventory_table'] !== null && $c['spec_uuid'] !== null) {
                // inventory_id is the unit identity; spec_uuid alone is the MODEL and
                // serial_number is legitimately NULL for a serial-less unit. [F-22]
                StateMachine::applyInventoryTransition(
                    $pdo,
                    $c['inventory_table'],
                    $c['spec_uuid'],
                    'installed',
                    $c['serial_number'],
                    isset($c['inventory_id']) ? (int)$c['inventory_id'] : null
                );
            }
        }
    }
}
