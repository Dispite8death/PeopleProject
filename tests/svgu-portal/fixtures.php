<?php
declare(strict_types=1);

use PeopleProject\Events\Contracts\EventsGateway;
use PeopleProject\Events\Http\ModuleProblem;

/** Синтетический порт: не содержит учёток университета, не открывает БД/сеть и не подменяет production-auth. */
final class SvguFakeGateway implements EventsGateway
{
    public int $writes = 0;
    public array $lastInput = [];

    /** @return array Личное синтетическое приглашение с полями, которые модель обязана не показывать. */
    public function invitations(): array
    {
        return [['id' => 'own-invite', 'requestId' => 'own-event', 'response' => 'pending', 'state' => 'pending',
            'userId' => 'do-not-show-person', 'groupId' => 'do-not-show-group', 'allowedActions' => ['accept', 'decline'],
            'request' => ['id' => 'own-event', 'title' => '<script>synthetic-title</script>', 'description' => 'Тестовый пример',
                'location' => 'Тестовая аудитория', 'startsAt' => '2026-12-20T10:00:00Z', 'endsAt' => '2026-12-20T11:00:00Z',
                'lifecycle' => 'active', 'participantCount' => 0, 'reservedCount' => 0, 'limit' => 2]]];
    }

    /** @param string $requestId Собственный ID. @return array Личный DTO. @throws ModuleProblem Чужое мероприятие скрыто. */
    public function invitation(string $requestId): array
    {
        if ($requestId !== 'own-event') ModuleProblem::raise(404, 'NOT_FOUND', 'Приглашение не найдено.');
        return $this->invitations()[0];
    }

    /** @param string $invitationId ID. @param array $input Только действие. @param string $operationKey Ключ. @return array Результат без БД. */
    public function respond(string $invitationId, array $input, string $operationKey): array
    {
        if ($invitationId !== 'own-invite') ModuleProblem::raise(404, 'NOT_FOUND', 'Приглашение не найдено.');
        $this->writes++;
        $this->lastInput = $input;
        return $this->invitations()[0];
    }
}

/** @param bool $condition Факт. @param string $message Причина. @return void Проверяет без вывода секретов. */
function svgu_check(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}

/** @param callable $operation Операция. @param string $message Проверяемая граница. @return void Требует исключение. */
function svgu_reject(callable $operation, string $message): void
{
    try {
        $operation();
    } catch (Throwable) {
        svgu_check(true, $message);
        return;
    }
    svgu_check(false, $message);
}

/** @param object $state Только локальное состояние теста. @return array Доверенный callback НЕ является примером auth production. */
function svgu_test_config(object $state): array
{
    return ['enabled' => true, 'trustedIdentityResolver' => fn(): array => [
        'id' => $state->id, 'roles' => ['student'], 'active' => true],
        'permissionResolver' => static fn(string $permission, array $viewer): bool => $permission === 'events.view'];
}
