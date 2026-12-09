<?php
declare(strict_types=1);
namespace PeopleProject\Portal\GroupCatalogue;

/** CLI-синхронизация: preview по умолчанию, явный hash, атомарный apply и запрет частичного pruning. */
final class SyncService
{
    /**
     * @param array $config Закрытый конфиг. @param array $command mode/roster/all/groups/hash из строгого CLI-парсера.
     * @param ?callable $sourceConnector Fake только теста. @param ?callable $targetConnector Fake только теста.
     * @return array Безопасный DTO; source rows не возвращаются. @throws \Throwable Ошибки очищает CLI-граница.
     */
    public static function run(array $config, array $command, ?callable $sourceConnector = null, ?callable $targetConnector = null): array
    {
        $options = Options::read($config);
        if ($command['mode'] === 'apply' && !$options['allowApply']) throw new Failure('APPLY_DISABLED', 'Применение не разрешено серверной настройкой allowApply.', 3);
        if ($command['mode'] === 'list') return Presenter::catalogue(Snapshot::read($options, [], $sourceConnector), $options['groupProvider']);
        if ($command['roster'] && !$options['allowRoster']) throw new Failure('ROSTER_DISABLED', 'Чтение состава с персональными данными отдельно не включено.', 3);
        $target = Destination::open($config, $options, $targetConnector);
        $selected = $command['all'] ? self::previousLabels($target['pdo'], $options['groupProvider']) : $command['groups'];
        $snapshot = Snapshot::read($options, $selected, $sourceConnector, $command['all']);
        if ($command['mode'] === 'preview') {
            return Presenter::plan(self::plan($target, $options, $snapshot, $command['roster']), 'preview');
        }
        return self::apply($target, $options, $snapshot, $command);
    }

    /** @param array $target PDO/fingerprint. @param array $options Политика. @param array $snapshot Полный read-only snapshot. @param bool $roster Режим ПДн. @return array Приватный план; ничего не записывает. */
    private static function plan(array $target, array $options, array $snapshot, bool $roster): array
    {
        $groups = GroupPlan::make($target['pdo'], $options['groupProvider'], $snapshot['groupNames'], $target['fingerprint'] . $snapshot['fingerprint']);
        $people = $roster ? RosterPlan::make($target['pdo'], $options['groupProvider'], $snapshot, $groups) : null;
        $plan = ['groupPlan' => $groups, 'roster' => $people, 'snapshot' => $snapshot];
        $plan['hash'] = hash('sha256', json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        return $plan;
    }

    /**
     * @param array $target Собственная БД. @param array $options Явное allowApply. @param array $snapshot Полный источник без partial.
     * @param array $command Подтверждённый hash. @return array Итог атомарного apply; при ошибке полностью откатывает локальные изменения.
     */
    private static function apply(array $target, array $options, array $snapshot, array $command): array
    {
        $db = $target['pdo'];
        if ($db->inTransaction()) throw new Failure('APP_TRANSACTION_ACTIVE', 'Нужна отдельная свободная целевая транзакция.');
        $db->beginTransaction();
        try {
            if ((string)$db->query('SELECT id FROM command_mutex WHERE id=1 FOR UPDATE')->fetchColumn() !== '1') throw new Failure('COMMAND_MUTEX_REQUIRED', 'Общая блокировка команд отсутствует.', 4);
            $plan = self::plan($target, $options, $snapshot, $command['roster']);
            if (!hash_equals($plan['hash'], $command['hash'])) throw new Failure('PREVIEW_CHANGED', 'Источник или локальные связи изменились. Повторите preview и проверьте новый diff.', 4);
            if ($plan['groupPlan']['conflicts'] || ($plan['roster']['conflicts'] ?? [])) throw new Failure('SOURCE_SYNC_CONFLICT', 'Сначала разрешите конфликты preview; частичное применение запрещено.', 4);
            $groups = GroupWriter::groups($db, $plan['groupPlan']);
            if ($plan['roster'] !== null) RosterWriter::apply($db, $options['groupProvider'], $plan['roster'], $groups);
            $db->commit();
            return Presenter::plan($plan, 'apply');
        } catch (\Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            throw $error;
        }
    }

    /** @param \PDO $db Собственная БД. @param string $provider Источник меток. @return list<string> Ранее привязанные метки для полного all-groups pruning; ручной rename даёт отказ. */
    private static function previousLabels(\PDO $db, string $provider): array
    {
        $q = $db->prepare("SELECT d.external_id,g.name FROM directory_groups d JOIN study_groups g ON g.id=d.group_id WHERE d.provider_id=? AND d.external_id LIKE 'label-v1-%' ORDER BY d.external_id LIMIT 5001");
        $q->execute([$provider]);
        $labels = [];
        while ($row = $q->fetch(\PDO::FETCH_ASSOC)) {
            if (count($labels) >= 5000) throw new Failure('LOCAL_MAPPING_LIMIT', 'Полный all-groups scope превышает безопасный предел; частичный состав запрещён.', 4);
            $label = Labels::normalize($row['name']);
            if ($label === null || Labels::key($label) !== $row['external_id']) throw new Failure('MAPPED_NAME_CHANGED', 'Ручное переименование привязанной группы требует явного разрешения конфликта.', 4);
            $labels[] = $label;
        }
        return $labels;
    }
}
