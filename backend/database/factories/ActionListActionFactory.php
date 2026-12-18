<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\ActionListAction>
 */
class ActionListActionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'action_list_id' => \App\Models\ActionList::factory(),
            'type' => 'email',
            'config' => [],
            'sort_order' => 0,
            'enabled' => true,
        ];
    }

    /**
     * Action belonging to a specific action list.
     */
    public function forList(\App\Models\ActionList $list): static
    {
        return $this->state(fn (array $attributes) => [
            'action_list_id' => $list->id,
        ]);
    }

    /**
     * Email action sending a template to reservation attendees.
     *
     * Config shape mirrors ActionListService::executeEmailAction:
     * 'template_id' + a 'recipients' flag array ('audience' would be ignored).
     */
    public function emailAction(\App\Models\EmailTemplate $template): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => 'email',
            'config' => ['template_id' => $template->id, 'recipients' => ['attendees' => true]],
        ]);
    }

    /**
     * Webhook action firing a webhook template.
     *
     * Config shape mirrors ActionListService::executeWebhookAction:
     * the service reads 'webhook_template_id', not a raw URL.
     */
    public function webhookAction(\App\Models\WebhookTemplate $template): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => 'webhook',
            'config' => ['webhook_template_id' => $template->id],
        ]);
    }

    /**
     * Setting-change action.
     *
     * Config shape mirrors ActionListService::executeChangeSettingAction:
     * 'setting_key' + 'setting_value' (not 'setting_name'/'value').
     */
    public function settingAction(string $name, mixed $value): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => 'change_setting',
            'config' => ['setting_key' => $name, 'setting_value' => $value],
        ]);
    }

    /**
     * Disabled action.
     */
    public function disabled(): static
    {
        return $this->state(fn (array $attributes) => [
            'enabled' => false,
        ]);
    }
}
