<?php

declare(strict_types=1);

namespace App\UI\Front\OaiPmh;

use App\Model\Database\Entity\Photos;
use App\Services\AppConfiguration;
use App\Services\AppDir;
use App\Services\OaiPmh\MetadataFormat\CcmmFormat;
use App\Services\OaiPmh\MetadataFormat\DublinCoreFormat;
use App\Services\OaiPmh\MetadataFormat\MetadataFormatInterface;
use App\Services\OaiPmh\OaiPmhRecordProviderInterface;
use App\UI\Base\UnsecuredPresenter;
use Nette\Application\AbortException;
use Nette\Application\BadRequestException;
use Nette\Utils\ProcessFailedException;
use Symfony\Component\Process\Process;

/**
 * OAI-PMH v2.0 presenter implementing all mandatory verbs.
 */
final class OaiPmhPresenter extends UnsecuredPresenter
{
    private const string OAI_PMH_VERSION = '2.0';
    private const string ADMIN_EMAIL = 'novotp@natur.cuni.cz';
    private const string REPOSITORY_NAME = 'Herbarium (Plant and Fungal) Photo Collections';
    public const string REPOSITORY_DOMAIN = 'herbarium.biodiversity.cz';
    public const string EARLIEST_DATESTAMP = '2024-01-01T00:00:00Z';

    public const string TIME_FORMAT = 'Y-m-d\TH:i:s\Z';
    private const int DEFAULT_PAGE_SIZE = 100;
    private const int MAX_PAGE_SIZE = 1000;

    /** @var MetadataFormatInterface[] */
    private array $metadataFormats;

    public function __construct(
        AppConfiguration $appConfiguration,
        private readonly OaiPmhRecordProviderInterface $recordProvider,
        private readonly DublinCoreFormat $dublinCoreFormat,
        private readonly CcmmFormat $ccmmFormat,
        private readonly AppDir $appDir,
    ) {
        parent::__construct($appConfiguration);

        $this->metadataFormats = [
            $this->dublinCoreFormat->getMetadataPrefix() => $this->dublinCoreFormat,
            $this->ccmmFormat->getMetadataPrefix() => $this->ccmmFormat,
        ];
    }

    public function actionDefault(?string $verb = null): void
    {
        $this->getHttpResponse()->setContentType('text/xml', 'UTF-8');
        $this->getHttpResponse()->setHeader('Cache-Control', 'no-cache, no-store, must-revalidate');
        $this->getHttpResponse()->setHeader('Pragma', 'no-cache');
        $this->getHttpResponse()->setHeader('Expires', '0');
        try {
            $writer = match ($verb) {
                'Identify' => $this->verbIdentify(),
                'ListMetadataFormats' => $this->verbListMetadataFormats(),
                'ListSets' => $this->verbListSets(),
                'ListIdentifiers' => $this->verbListIdentifiers(),
                'ListRecords' => $this->verbListRecords(),
                'GetRecord' => $this->verbGetRecord(),
                null => throw new BadRequestException('Missing verb parameter', 400),
                default => throw new BadRequestException('Illegal verb: '.$verb, 400),
            };
            $writer->endElement(); // OAI-PMH
            $writer->endDocument();
            $xml = $writer->outputMemory();
            //             $xml = $this->transformXml($xml);
            echo $xml;
            $this->terminate();
        } catch (BadRequestException $e) {
            //                        $this->error($e->getMessage());
            $writer = $this->createErrorResponse(
                $this->getValidRequestVerb($verb),
                $e->getMessage(),
                $this->mapHttpCodeToOaiError($e->getCode()),
            );
            $writer->endElement(); // OAI-PMH
            $writer->endDocument();
            echo $writer->outputMemory();
            $this->terminate();
        } catch (AbortException $e) {
            throw $e;
        } catch (\Throwable $e) {
            //            throw $e;
            $writer = $this->createErrorResponse(
                $this->getValidRequestVerb($verb),
                'Internal repository error',
                'badArgument',
            );
            $writer->endElement(); // OAI-PMH
            $writer->endDocument();
            echo $writer->outputMemory();
            $this->terminate();
        }
    }

    private function verbIdentify(): \XMLWriter
    {
        $writer = $this->createXMLWriter('Identify');

        $writer->startElement('Identify');
        $writer->writeElement('repositoryName', self::REPOSITORY_NAME);
        $writer->writeElement('baseURL', $this->getBaseUrl());
        $writer->writeElement('protocolVersion', self::OAI_PMH_VERSION);
        $writer->writeElement('adminEmail', self::ADMIN_EMAIL);
        $writer->writeElement('earliestDatestamp',
            $this->recordProvider->getEarliestDatestamp()?->setTimezone(new \DateTimeZone('UTC'))->format(OaiPmhPresenter::TIME_FORMAT) ?? self::EARLIEST_DATESTAMP);
        $writer->writeElement('deletedRecord', 'persistent');
        $writer->writeElement('granularity', 'YYYY-MM-DDThh:mm:ssZ');
        $this->getGeneralDescriptions($writer);

        $writer->endElement();

        return $writer;
    }

    private function getGeneralDescriptions(\XMLWriter $writer): void
    {
        $writer->startElement('description');

        $writer->startElementNS(
            null,
            'oai-identifier',
            'http://www.openarchives.org/OAI/2.0/oai-identifier'
        );

        $writer->writeAttributeNS(
            'xsi',
            'schemaLocation',
            'http://www.w3.org/2001/XMLSchema-instance',
            'http://www.openarchives.org/OAI/2.0/oai-identifier '.
            'http://www.openarchives.org/OAI/2.0/oai-identifier.xsd'
        );

        $writer->writeElement('scheme', 'oai');
        $writer->writeElement('repositoryIdentifier', self::REPOSITORY_DOMAIN);
        $writer->writeElement('delimiter', ':');
        $writer->writeElement(
            'sampleIdentifier',
            'oai:'.self::REPOSITORY_DOMAIN.':ark:/12661/nrp1HERB/PR/207734/37900'
        );

        $writer->endElement(); // oai-identifier
        $writer->endElement(); // description
    }

    private function verbListMetadataFormats(): \XMLWriter
    {
        $writer = $this->createXMLWriter('ListMetadataFormats');

        $writer->startElement('ListMetadataFormats');
        foreach ($this->metadataFormats as $format) {
            $writer->startElement('metadataFormat');
            $writer->writeElement('metadataPrefix', $format->getMetadataPrefix());
            $writer->writeElement('schema', $format->getSchema());
            $writer->writeElement('metadataNamespace', $format->getMetadataNamespace());
            $writer->endElement();
        }
        $writer->endElement();

        return $writer;
    }

    private function verbListSets(): \XMLWriter
    {
        $writer = $this->createXMLWriter('ListSets');

        $writer->startElement('ListSets');
        foreach ($this->recordProvider->getAvailableSets() as $setSpec => $setName) {
            $writer->startElement('set');
            $writer->writeElement('setSpec', $setSpec);
            $writer->writeElement('setName', $setName);
            $writer->endElement();
        }
        $writer->endElement();

        return $writer;
    }

    private function verbListIdentifiers(): \XMLWriter
    {
        return $this->getListRecordsOrIdentifiers(false);
    }

    private function verbListRecords(): \XMLWriter
    {
        return $this->getListRecordsOrIdentifiers(true);
    }

    private function getListRecordsOrIdentifiers(bool $includeMetadata): \XMLWriter
    {
        $request = $this->getHttpRequest();
        $metadataPrefix = $request->getQuery('metadataPrefix');
        $from = $request->getQuery('from');
        $until = $request->getQuery('until');
        $set = $request->getQuery('set');
        $resumptionToken = $request->getQuery('resumptionToken');

        // Validate metadata prefix
        if (!$resumptionToken && (!$metadataPrefix || !isset($this->metadataFormats[$metadataPrefix]))) {
            throw new BadRequestException('Invalid or missing metadataPrefix', 400);
        }

        // Parse resumption token or use parameters
        [$offset, $totalRecords, $metadataPrefix, $from, $until, $set] =
            $this->parseResumptionToken($resumptionToken, $metadataPrefix, $from, $until, $set);

        // Validate and parse dates
        $fromDate = $from ? $this->parseDate($from) : null;
        $untilDate = $until ? $this->parseDate($until) : null;

        if ($fromDate && $untilDate && $fromDate > $untilDate) {
            throw new BadRequestException('from date must be earlier than until date', 400);
        }

        // completeListSize has to reflect the filtered result set of this request,
        // not the whole repository. It is counted once at the beginning of the
        // sequence and then carried within the resumption tokens.
        if (!$resumptionToken) {
            $totalRecords = $this->recordProvider->getRecordsCount($fromDate, $untilDate, $set);
        }

        // Get records
        $limit = self::DEFAULT_PAGE_SIZE;
        $records = $this->recordProvider->getRecords($fromDate, $untilDate, $set, $offset, $limit + 1);

        // Buffer at most limit+1 records, so that an empty result set can be
        // detected before the <ListRecords>/<ListIdentifiers> container is opened.
        $bufferedRecords = [];
        foreach ($records as $photo) {
            $bufferedRecords[] = $photo;

            if (count($bufferedRecords) > $limit) {
                break;
            }
        }

        // Release the cursor of the (possibly not fully consumed) result iterable
        // before metadata serialization starts to issue further queries.
        unset($records);

        // OAI-PMH 2.0, section 3.6: an empty list must be reported as an
        // <error code="noRecordsMatch"/> instead of an empty container element
        // (which would also be invalid according to the OAI-PMH XML schema).
        if ([] === $bufferedRecords) {
            throw new BadRequestException('The combination of the values of the from, until, and set parameters of the request results in an empty list.', 409);
        }

        $verb = $includeMetadata ? 'ListRecords' : 'ListIdentifiers';
        $writer = $this->createXMLWriter($verb);

        $writer->startElement($verb);

        $format = $this->metadataFormats[$metadataPrefix];
        $hasMore = count($bufferedRecords) > $limit;

        foreach (array_slice($bufferedRecords, 0, $limit) as $photo) {
            $this->writeRecordElement($writer, $photo, $format, $includeMetadata);
        }

        // Add resumption token if needed
        if ($hasMore) {
            $newOffset = $offset + $limit;
            $newToken = $this->createResumptionToken($newOffset, $totalRecords, $metadataPrefix, $from, $until, $set);

            $writer->startElement('resumptionToken');
            $writer->text($newToken);
            $writer->writeAttribute('cursor', (string) $offset);
            if ($totalRecords > 0) {
                $writer->writeAttribute('completeListSize', (string) $totalRecords);
            }
            $writer->endElement();
        } elseif ($resumptionToken) {
            // Empty resumption token to indicate end of list
            $writer->writeElement('resumptionToken');
        }
        $writer->endElement();

        return $writer;
    }

    private function verbGetRecord(): \XMLWriter
    {
        $request = $this->getHttpRequest();
        $identifier = $request->getQuery('identifier');
        $metadataPrefix = $request->getQuery('metadataPrefix');

        if (!$identifier) {
            throw new BadRequestException('Missing identifier parameter', 400);
        }

        if (!$metadataPrefix || !isset($this->metadataFormats[$metadataPrefix])) {
            throw new BadRequestException('Invalid or missing metadataPrefix', 400);
        }

        $photo = $this->recordProvider->getRecord($identifier);
        if (!$photo) {
            throw new BadRequestException('Record does not exist', 404);
        }

        $writer = $this->createXMLWriter('GetRecord');
        $writer->startElement('GetRecord');
        $format = $this->metadataFormats[$metadataPrefix];
        $this->writeRecordElement($writer, $photo, $format, true);
        $writer->endElement();

        return $writer;
    }

    private function writeRecordElement(
        \XMLWriter $writer,
        Photos $photo,
        MetadataFormatInterface $format,
        bool $includeMetadata,
    ): void {
        if ($includeMetadata) {
            $writer->startElement('record');
        }
        // Header
        $writer->startElement('header');

        $identifier = $this->recordProvider->generateIdentifier($photo);
        $writer->writeElement('identifier', $identifier);
        $writer->writeElement('datestamp', $photo->lastEdit->setTimezone(new \DateTimeZone('UTC'))->format(OaiPmhPresenter::TIME_FORMAT));

        // Set specs
        $writer->writeElement('setSpec', $photo->herbarium->acronym);

        $writer->endElement(); // header

        if ($includeMetadata) {
            $writer->startElement('metadata');

            // $format->toXml() by měl vracet DOMDocument nebo DOMElement
            // pokud vrací DOMDocument, můžeme převést na string a vložit do writeru
            $metadataContent = $format->toXml($photo, $identifier);

            // Převod DOMDocument/DomElement na string
            $xmlString = $metadataContent instanceof \DOMDocument
                ? $metadataContent->saveXML($metadataContent->documentElement)
                : $metadataContent->ownerDocument->saveXML($metadataContent);

            $writer->writeRaw($xmlString);

            $writer->endElement(); // metadata
        }
        if ($includeMetadata) {
            $writer->endElement(); // record
        }
    }

    private function createXMLWriter(?string $verb): \XMLWriter
    {
        $writer = new \XMLWriter();
        $writer->openMemory();
        $writer->startDocument('1.0', 'UTF-8');

        // root element s namespace
        $writer->startElementNS(null, 'OAI-PMH', 'http://www.openarchives.org/OAI/2.0/');
        $writer->writeAttributeNS(
            'xsi',
            'schemaLocation',
            'http://www.w3.org/2001/XMLSchema-instance',
            'http://www.openarchives.org/OAI/2.0/ http://www.openarchives.org/OAI/2.0/OAI-PMH.xsd'
        );

        // responseDate
        $writer->writeElement('responseDate', new \DateTimeImmutable()->setTimezone(new \DateTimeZone('UTC'))->format(OaiPmhPresenter::TIME_FORMAT));

        // request element
        $writer->startElement('request');
        if (null !== $verb) {
            $writer->writeAttribute('verb', $verb);
        }
        foreach ($this->getHttpRequest()->getQuery() as $param => $value) {
            if ('verb' !== $param && null !== $value && '' !== $value) {
                $writer->writeAttribute($param, (string) $value);
            }
        }
        $writer->text($this->getBaseUrl());
        $writer->endElement(); // request

        return $writer;
    }

    /**
     * Return the verb if it is one of the six valid OAI-PMH verbs, null otherwise.
     * Error responses echo the verb in the <request> element only when valid,
     * since the OAI-PMH XML schema defines the verb attribute as an enumeration.
     */
    private function getValidRequestVerb(?string $verb): ?string
    {
        $validVerbs = [
            'Identify',
            'ListMetadataFormats',
            'ListSets',
            'ListIdentifiers',
            'ListRecords',
            'GetRecord',
        ];

        return in_array($verb, $validVerbs, true) ? $verb : null;
    }

    private function createErrorResponse(?string $verb, string $message, string $code): \XMLWriter
    {
        $writer = $this->createXMLWriter($verb);
        $writer->startElement('error');
        $writer->writeAttribute('code', $code);
        $writer->text($message);
        $writer->endElement();

        return $writer;
    }

    private function getBaseUrl(): string
    {
        $request = $this->getHttpRequest();

        return $request->getUrl()->getBaseUrl().'oai-pmh';
    }

    private function parseDate(string $date): \DateTimeInterface
    {
        // Support both date (YYYY-MM-DD) and datetime (YYYY-MM-DDTHH:MM:SSZ) formats
        $formats = ['Y-m-d\TH:i:s\Z', 'Y-m-d\TH:i:sP', 'Y-m-d'];

        foreach ($formats as $format) {
            $parsed = \DateTimeImmutable::createFromFormat($format, $date);
            if (false !== $parsed) {
                return $parsed;
            }
        }

        throw new BadRequestException('Invalid date format: '.$date, 400);
    }

    private function parseResumptionToken(
        ?string $token,
        ?string $metadataPrefix,
        ?string $from,
        ?string $until,
        ?string $set,
    ): array {
        if ($token) {
            $decoded = base64_decode($token, true);
            if (false === $decoded) {
                throw new BadRequestException('Invalid resumption token', 503);
            }

            $data = json_decode($decoded, true);
            if (!is_array($data)) {
                throw new BadRequestException('Invalid resumption token', 503);
            }

            $tokenOffset = $data['offset'] ?? 0;
            if (!is_int($tokenOffset) || 0 > $tokenOffset) {
                throw new BadRequestException('Invalid resumption token offset', 503);
            }

            // The metadata format is carried by the token, an unknown prefix means
            // a corrupted or foreign token (it must not leak into the format lookup).
            $tokenMetadataPrefix = $data['metadataPrefix'] ?? null;
            if (!is_string($tokenMetadataPrefix) || !isset($this->metadataFormats[$tokenMetadataPrefix])) {
                throw new BadRequestException('Invalid resumption token metadataPrefix', 503);
            }

            return [
                $tokenOffset,
                is_int($data['total'] ?? null) ? $data['total'] : 0,
                $tokenMetadataPrefix,
                is_string($data['from'] ?? null) ? $data['from'] : null,
                is_string($data['until'] ?? null) ? $data['until'] : null,
                is_string($data['set'] ?? null) ? $data['set'] : null,
            ];
        }

        // Total record count is unknown here, dates are not parsed yet - see the caller
        return [0, 0, $metadataPrefix, $from, $until, $set];
    }

    private function createResumptionToken(
        int $offset,
        int $total,
        string $metadataPrefix,
        ?string $from,
        ?string $until,
        ?string $set,
    ): string {
        $data = [
            'offset' => $offset,
            'total' => $total,
            'metadataPrefix' => $metadataPrefix,
            'from' => $from,
            'until' => $until,
            'set' => $set,
        ];

        return base64_encode(json_encode($data));
    }

    private function mapHttpCodeToOaiError(int $code): string
    {
        return match ($code) {
            400 => 'badArgument',
            404 => 'idDoesNotExist',
            409 => 'noRecordsMatch',
            422 => 'cannotDisseminateFormat',
            503 => 'badResumptionToken',
            default => 'badArgument',
        };
    }

    private function transformXml(string $xml): string
    {
        $stylesheet = $this->appDir->getPath('Resources')
            .'/ccmm-2.0.0-to-1.1.0.xslt';

        $inputFile = tempnam(sys_get_temp_dir(), 'oai-in-');
        $outputFile = tempnam(sys_get_temp_dir(), 'oai-out-');

        if (false === $inputFile || false === $outputFile) {
            throw new \RuntimeException('Could not create temporary XML files.');
        }

        try {
            if (false === file_put_contents($inputFile, $xml)) {
                throw new \RuntimeException('Could not write input XML.');
            }

            $process = new Process([
                'java',
                '-cp',
                '/opt/saxon/*',
                'net.sf.saxon.Transform',
                '-s:'.$inputFile,
                '-xsl:'.$stylesheet,
                '-o:'.$outputFile,

                'licence-strategy=most-frequent',
                'fallback-licence-iri=',
                'emit-terms-notes=true',
                'placeholder=:unkn',
                'schema-location=https://model.ccmm.cz/research-data/1.1.0/dataset/schema.xsd',
            ]);

            $process->setTimeout(120);
            $process->mustRun();

            $result = file_get_contents($outputFile);

            if (false === $result) {
                throw new \RuntimeException('Could not read transformed XML.');
            }

            return $result;
        } catch (ProcessFailedException $e) {
            throw new \RuntimeException('Saxon XML transformation failed: '.$e->getProcess()->getErrorOutput(), previous: $e);
        } finally {
            @unlink($inputFile);
            @unlink($outputFile);
        }
    }
}
