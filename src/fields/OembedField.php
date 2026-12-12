<?php
/**
 * oEmbed plugin for Craft CMS 3.x
 *
 * A simple plugin to extract media information from websites, like youtube videos, twitter statuses or blog articles.
 *
 * @link      https://github.com/wrav
 * @copyright Copyright (c) 2017 reganlawton
 */

namespace wrav\oembed\fields;

use Craft;
use craft\base\ElementInterface;
use craft\base\Field;
use craft\elements\MatrixBlock as MatrixBlockElement;
use craft\gql\arguments\elements\MatrixBlock as MatrixBlockArguments;
use craft\gql\resolvers\elements\MatrixBlock as MatrixBlockResolver;
use craft\gql\types\generators\MatrixBlockType as MatrixBlockTypeGenerator;
use craft\gql\types\QueryArgument;
use craft\helpers\ArrayHelper;
use craft\helpers\Gql as GqlHelper;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use GraphQL\Type\Definition\Type;
use wrav\oembed\gql\OembedFieldTypeGenerator;
use wrav\oembed\Oembed;
use yii\db\Schema;
use wrav\oembed\models\OembedModel;

/**
 * OembedField Field
 *
 * @author    reganlawton
 * @package   Oembed
 * @since     1.0.0
 */
class OembedField extends Field
{
    // Public Properties
    // =========================================================================

    /**
     * @var string
     */
    public $url = '';

    /**
     * @var mixed|null
     */
    protected $value;

    // Static Methods
    // =========================================================================

    /**
     * @return string The display name of this class.
     */
    public static function displayName(): string
    {
        return Craft::t('oembed', 'oEmbed');
    }

    // Public Methods
    // =========================================================================

    /**
     * @return array
     */
    public function rules(): array
    {
        $rules = parent::rules();
        return $rules;
    }

    /**
     * @return string The column type. [[\yii\db\QueryBuilder::getColumnType()]] will be called
     *                to convert the give column type to the physical one. For example, `string` will be converted
     *                as `varchar(255)` and `string(100)` becomes `varchar(100)`. `not null` will automatically be
     *                appended as well.
     * @see \yii\db\QueryBuilder::getColumnType()
     */
    public function getContentColumnType(): string
    {
        return Schema::TYPE_TEXT;
    }

    /**
     * @inheritdoc
     * @since 3.3.0
     */
    public function getContentGqlType(): \GraphQL\Type\Definition\Type|array
    {
        $typeArray = OembedFieldTypeGenerator::generateTypes($this);

        $handle = $this->handle;

        return [
            'name' => $handle,
            'description' => "Oembed field",
            'type' => array_shift($typeArray),
            // The `args` array specifies the GraphQL arguments that the `embed` function accepts so we can apply options for the oEmbed service
            'args' => [
                'options' => [
                    'name' => 'options',
                    'type' => Type::string(),
                    'description' => 'This should be a JSON-encoded string.',
                ],
                'cacheProps' => [
                    'name' => 'cacheProps',
                    'type' => Type::string(),
                    'description' => 'This should be a JSON-encoded string.',
                ],
            ],
            // Use the `resolve` method to convert the field value into a format that can be used by the oEmbed services embed method
            'resolve' => function($source, $arguments) use ($handle) {
                // An empty field resolves to null: normalizeValue() returns null for an empty
                // required field and an OembedModel with an empty URL for an empty optional one.
                $value = $source[$handle] ?? null;
                $url = $value['url'] ?? null;

                if (!$url) {
                    return null;
                }

                if (isset($arguments['options'])) {
                    $arguments['options'] = Json::decode($arguments['options']);
                }
                if (isset($arguments['cacheProps'])) {
                    $arguments['cacheProps'] = Json::decode($arguments['cacheProps']);
                }

                $embed = Oembed::getInstance()->oembedService->embed($url, $arguments['options'] ?? [], $arguments['cacheProps'] ?? []);

                return $embed;
            }
        ];
    }

    /**
     * Detect whether a string contains HTML tags (e.g. an embed code pasted instead of a URL).
     */
    private function isHtmlEmbedCode(string $value): bool
    {
        return trim($value) !== strip_tags(trim($value));
    }

    /**
     * Normalize a URL by adding https:// scheme if missing.
     *
     * @param string $url The URL to normalize
     * @return string The normalized URL
     */
    private function normalizeUrl(string $url): string
    {
        $url = trim($url);

        if (empty($url)) {
            return $url;
        }

        // If URL already has a scheme, return as-is
        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }

        // If URL starts with //, add https:
        if (str_starts_with($url, '//')) {
            return 'https:' . $url;
        }

        // Add https:// to URLs without a scheme
        return 'https://' . $url;
    }

    /**
     * @param mixed                 $value   The raw field value
     * @param ElementInterface|null $element The element the field is associated with, if there is one
     *
     * @return mixed The prepared field value
     */
    public function normalizeValue(mixed $value, ?craft\base\ElementInterface $element = null): mixed
    {
        // If null, don't proceed
        if ($value === null) {
            if ($this->required) {
                return null;
            }

            return new OembedModel(null);
        }

        // If an instance of `OembedModel` and URL is set, return it
        if ($value instanceof OembedModel && $value->url) {
            $normalizedUrl = $this->normalizeUrl($value->url);
            if ($this->isHtmlEmbedCode($normalizedUrl)) {
                return new OembedModel(null);
            }
            if (UrlHelper::isFullUrl($normalizedUrl)) {
                return $this->value = new OembedModel($normalizedUrl);
            } else {
                // If we get here, something's gone wrong
                return new OembedModel(null);
            }
        }

        // If JSON object string, decode it and use that as the value
        $value = Json::decodeIfJson($value); // Returns an array

        // If array with `url` attribute, that's our url so update the value
        // Run `getValue` to avoid https://github.com/wrav/oembed/issues/74
        while(is_array($value)) {
            $value = ArrayHelper::getValue($value, 'url');
        }

        // Normalize URL by adding scheme if missing (fixes #177)
        if (is_string($value)) {
            $value = $this->normalizeUrl($value);
        }

        // Reject HTML embed codes — catches raw HTML and any already-prefixed bad data (fixes #181)
        if (is_string($value) && $this->isHtmlEmbedCode($value)) {
            return new OembedModel(null);
        }

        // If URL string, return an instance of `OembedModel`
        if (is_string($value) && UrlHelper::isFullUrl($value)) {
            return $this->value = new OembedModel($value);
        }

        // If we get here, something's gone wrong
        return new OembedModel(null);
    }

    /**
     * Modifies an element query.
     *
     * @param ElementInterface $query The element query
     * @param mixed            $value The value that was set on this field's corresponding [[ElementCriteriaModel]]
     *                                param, if any.
     * @return null|false `false` in the event that the method is sure that no elements are going to be found.
     */
    public function serializeValue(mixed $value, ?craft\base\ElementInterface $element = null): mixed
    {
        return parent::serializeValue($value, $element);
    }

    /**
     * @return string|null
     */
    public function getSettingsHtml(): ?string
    {
        return null;
    }

    /**
     * @inheritdoc
     */
    public function getElementValidationRules(): array
    {
        $rules = parent::getElementValidationRules();
        $handle = $this->handle;

        $rules[] = [
            $handle,
            function($attribute, $params) use ($handle) {
                $request = Craft::$app->getRequest();
                if (!$request instanceof \craft\web\Request || !$request->getIsPost()) {
                    return;
                }
                $fields = $request->getBodyParam('fields', []);
                $rawValue = $fields[$handle] ?? null;
                if (is_string($rawValue) && $rawValue !== strip_tags($rawValue)) {
                    $this->addError($attribute, Craft::t('oembed', 'Please enter a URL, not an HTML embed code.'));
                }
            },
        ];

        return $rules;
    }

    /**
     * @param ElementInterface|null $element The element the field is associated with, if there is one
     * @param mixed                 $value   The field's value. This will either be the [[normalizeValue() normalized
     *                                       value]], raw POST data (i.e. if there was a validation error), or null
     * @return string The input HTML.
     */
    public function getInputHtml($value, ElementInterface $element = null): string
    {
        $settings = Oembed::getInstance()->getSettings();
        $hidden = $settings['previewHidden'];
        $previewIcon = $hidden ? 'expand' : 'collapse';

        // Safely extract the URL string and detect HTML embed codes (#181)
        $urlString = '';
        $isHtmlInput = false;
        if ($value instanceof OembedModel) {
            $urlString = is_string($value->url) ? $value->url : '';
        } elseif (is_string($value)) {
            if ($this->isHtmlEmbedCode($value)) {
                $isHtmlInput = true;
            } else {
                $urlString = $value;
            }
        }

        $input = '<input name="'.$this->handle.'" class="text nicetext fullwidth oembed-field" value="'.htmlspecialchars($urlString, ENT_QUOTES, 'UTF-8').'" />';
        $preview = '<div class="oembed-header">
                      <p class="fullwidth"><strong>Preview</strong> <span class="right" data-icon-after="'.$previewIcon.'"></span></p>
                    </div>';

        if ($isHtmlInput) {
            $preview .= '<div class="oembed-preview"><p class="error">'.Craft::t('oembed', 'Please enter a URL, not an HTML embed code.').'</p></div>';
        } elseif ($value) {
            try {
                if ($embed = new OembedModel($value)) {
                    $embed = $embed->embed();

                    $hiddenClass = $hidden ? 'hidden' : '';

                    if (!empty($embed)) {
                        $preview .= '<div class="oembed-preview '.$hiddenClass.'">'.$embed->code.'</div>';
                    } else {
                        $preview .= '<div class="oembed-preview '.$hiddenClass.'"><p class="error">Please check your URL.</p></div>';
                    }
                }
            } catch (\Exception $exception) {
                $preview .= '<div class="oembed-preview"><p class="error">Please check your URL.</p></div>';
            }
        } else {
            $preview .= '<div class="oembed-preview"></div>';
        }
        return $input.$preview;
    }
}
