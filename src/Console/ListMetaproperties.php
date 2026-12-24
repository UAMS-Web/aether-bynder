<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use UAMSWeb\Aether\Bynder\Api\Client;
use UAMSWeb\Aether\Bynder\Api\Exceptions\BynderRequestFailed;
use UAMSWeb\Aether\Bynder\Api\MetapropertyOption;
use UAMSWeb\Aether\Bynder\Mapping\BynderMetadata;
use UAMSWeb\Aether\Bynder\MissingConfiguration;

/**
 * Lists the portal's metaproperties, with the source name a mapping uses for
 * each and its options' names and labels (UAMS-Web/aether-bynder#8).
 */
#[Description("List the Bynder portal's metaproperties and their options, to help map them onto asset fields")]
#[Signature('aether-bynder:metaproperties')]
final class ListMetaproperties extends Command
{
    /**
     * List the metaproperties.
     *
     * @param  Client  $client  The Bynder client.
     * @return int `SUCCESS`, or `FAILURE` when Bynder cannot be asked.
     */
    public function handle(Client $client): int
    {
        // Ask Bynder, reporting why it could not be asked
        try {
            $metaproperties = $client->metaproperties();
        } catch (BynderRequestFailed|MissingConfiguration $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($metaproperties === []) {
            $this->components->info('The portal has no metaproperties.');

            return self::SUCCESS;
        }

        // One row per metaproperty, its options as name and label
        $rows = [];
        foreach ($metaproperties as $metaproperty) {
            $rows[] = [
                BynderMetadata::PROPERTY_PREFIX.$metaproperty->name,
                $metaproperty->label,
                $metaproperty->type ?? '',
                implode("\n", array_map(static fn (MetapropertyOption $option): string => $option->name.' ('.$option->label.')', $metaproperty->options)),
            ];
        }

        $this->table(['Source', 'Label', 'Type', 'Options'], $rows);

        return self::SUCCESS;
    }
}
