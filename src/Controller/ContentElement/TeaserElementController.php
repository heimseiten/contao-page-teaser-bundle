<?php

declare(strict_types=1);

/*
 * This file is part of the "Seitenteaser" bundle.
 *
 * (c) Niels Hegmans <info@heimseiten.de>
 *
 * @license GPL-3.0-or-later
 * @link https://github.com/heimseiten/contao-page-teaser-bundle
 */

namespace Heimseiten\ContaoPageTeaserBundle\Controller\ContentElement;

use Contao\ArticleModel;
use Contao\ContentModel;
use Contao\Controller;
use Contao\CoreBundle\Controller\ContentElement\AbstractContentElementController;
use Contao\CoreBundle\DependencyInjection\Attribute\AsContentElement;
use Contao\CoreBundle\Filesystem\FilesystemUtil;
use Contao\CoreBundle\Filesystem\SortMode;
use Contao\CoreBundle\Filesystem\VirtualFilesystem;
use Contao\CoreBundle\Fragment\FragmentCompositor;
use Contao\CoreBundle\Fragment\Reference\ContentElementReference;
use Contao\CoreBundle\Image\Studio\Figure;
use Contao\CoreBundle\Image\Studio\Studio;
use Contao\CoreBundle\Routing\ContentUrlGenerator;
use Contao\CoreBundle\Twig\FragmentTemplate;
use Contao\Date;
use Contao\LayoutModel;
use Contao\PageModel;
use Contao\StringUtil;
use Contao\Validator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Renders a list of teasers for other pages.
 *
 * For each target page a title, a short text and a teaser image are collected.
 * The image is taken from the page image of the Contao core (Contao 6, or the
 * primary page image bundle under Contao 5.7) if set, then from the page image of
 * terminal42/contao-pageimage; otherwise the first image the current visitor can
 * see in the content elements of the page's articles is used (image, gallery,
 * image link, elements with an image, also inside nested elements).
 */
#[AsContentElement(type: 'teaser_element', category: 'links', template: 'content_element/teaser_element')]
class TeaserElementController extends AbstractContentElementController
{
    public function __construct(
        private readonly Studio $studio,
        private readonly ContentUrlGenerator $urlGenerator,
        private readonly VirtualFilesystem $filesStorage,
        private readonly FragmentCompositor $compositor,
        private readonly array $validExtensions,
    ) {
    }

    protected function getResponse(FragmentTemplate $template, ContentModel $model, Request $request): Response
    {
        [$size, $titleFromName, $withoutText, $showCaption] = $this->getLayoutConfig();

        $items = [];

        foreach ($this->findTeaserPages($model) as $page) {
            try {
                $href = $this->urlGenerator->generate($page, [], UrlGeneratorInterface::ABSOLUTE_PATH);
            } catch (RoutingException) {
                // Skip pages that cannot be turned into a URL (e.g. folders)
                continue;
            }

            // Page name (tl_page.title) or meta title (tl_page.pageTitle, falling back to
            // the page name); an explicit teaser headline always wins
            $title = $titleFromName ? $page->title : ($page->pageTitle ?: $page->title);

            $items[] = [
                'href' => $href,
                'title' => strip_tags((string) ($page->teaser_headline ?: $title)),
                'text' => $withoutText ? '' : strip_tags((string) ($page->teaser_text ?: $page->description)),
                'newWindow' => (bool) $page->target,
                'cssClass' => (string) $page->cssClass,
                'figure' => $this->buildFigure($page, $size),
            ];
        }

        $template->set('items', $items);
        $template->set('teaser_max_width', $model->teaser_max_width);
        $template->set('teaser_min_width', $model->teaser_min_width);
        $template->set('teaser_show_caption', $showCaption);

        return $template->getResponse();
    }

    /**
     * Reads the teaser image size, the "title from page name" flag, the "hide text"
     * flag and the "show caption" flag from the current layout.
     *
     * @return array{0: array|int|string|null, 1: bool, 2: bool, 3: bool}
     */
    private function getLayoutConfig(): array
    {
        $page = $this->getPageModel();

        if (!$page instanceof PageModel) {
            return [null, false, false, false];
        }

        $page->loadDetails();

        $layout = LayoutModel::findByPk($page->layoutId);

        if (!$layout instanceof LayoutModel) {
            return [null, false, false, false];
        }

        $size = StringUtil::deserialize($layout->teaser_image_size_id);

        // The image size picker stores [width, height, sizeId]; only use it when set
        if (!\is_array($size) || empty($size[2])) {
            $size = null;
        }

        return [$size, (bool) $layout->teaser_title_from_name, (bool) $layout->teaser_without_text, (bool) $layout->teaser_show_caption];
    }

    /**
     * Resolves the target pages of the teaser.
     *
     * @return array<PageModel>
     */
    private function findTeaserPages(ContentModel $model): array
    {
        $selected = array_values(array_filter(array_map(
            'intval',
            StringUtil::deserialize($model->teaser_pages, true),
        )));

        $current = $this->getPageModel();
        $currentId = $current instanceof PageModel ? (int) $current->id : null;

        // Explicit page selection
        if ($selected) {
            return $model->teaser_only_sub_pages
                ? $this->findVisibleChildren($selected, $currentId, true)
                : $this->findVisiblePages($selected, $currentId);
        }

        if (!$current instanceof PageModel) {
            return [];
        }

        // No selection: children of the current page, falling back to its siblings
        $pages = $this->findVisibleChildren([(int) $current->id], null, true);

        if (!$pages) {
            $pages = $this->findVisibleChildren([(int) $current->pid], $currentId, true);
        }

        return $pages;
    }

    /**
     * @param array<int> $pids
     *
     * @return array<PageModel>
     */
    private function findVisibleChildren(array $pids, int|null $excludeId, bool $excludeHidden): array
    {
        if (!$pids) {
            return [];
        }

        $time = Date::floorToMinute();
        $pidList = implode(',', $pids);

        $columns = [
            "tl_page.pid IN ($pidList)",
            "tl_page.type != 'folder'",
            "tl_page.type != 'error_404'",
            "tl_page.published = '1'",
            "(tl_page.start = '' OR tl_page.start <= $time)",
            "(tl_page.stop = '' OR tl_page.stop > $time)",
        ];

        if ($excludeHidden) {
            $columns[] = "tl_page.hide = ''";
        }

        if ($excludeId) {
            $columns[] = "tl_page.id != $excludeId";
        }

        $order = \count($pids) > 1 ? "FIELD(tl_page.pid, $pidList), tl_page.sorting" : 'tl_page.sorting';

        $pages = PageModel::findBy($columns, [], ['order' => $order]);

        return $pages ? $pages->getModels() : [];
    }

    /**
     * @param array<int> $ids
     *
     * @return array<PageModel>
     */
    private function findVisiblePages(array $ids, int|null $excludeId): array
    {
        if (!$ids) {
            return [];
        }

        $time = Date::floorToMinute();
        $idList = implode(',', $ids);

        $columns = [
            "tl_page.id IN ($idList)",
            "tl_page.type != 'folder'",
            "tl_page.type != 'error_404'",
            "tl_page.published = '1'",
            "(tl_page.start = '' OR tl_page.start <= $time)",
            "(tl_page.stop = '' OR tl_page.stop > $time)",
        ];

        if ($excludeId) {
            $columns[] = "tl_page.id != $excludeId";
        }

        $pages = PageModel::findBy($columns, [], ['order' => "FIELD(tl_page.id, $idList)"]);

        return $pages ? $pages->getModels() : [];
    }

    /**
     * Builds the teaser image. The page image of the Contao core has precedence,
     * followed by the page image of terminal42/contao-pageimage; otherwise the first
     * visible image of the page's visible content elements is used.
     */
    private function buildFigure(PageModel $page, array|int|string|null $size): Figure|null
    {
        // 1. Page image of the Contao core (Contao 6, or the primary page image
        //    bundle under Contao 5.7). Reading the property is safe even when the
        //    column does not exist: Model::__get() then returns null.
        if ($figure = $this->createFigure($page->primaryImage, $size)) {
            return $figure;
        }

        // 2. Page image (terminal42/contao-pageimage)
        foreach (StringUtil::deserialize($page->pageImage, true) as $uuid) {
            if ($figure = $this->createFigure($uuid, $size)) {
                return $figure;
            }
        }

        // 3. First visible image in the visible articles of the page. A protected page
        //    (also through a parent page) keeps its content images to its members.
        if (!Controller::isVisibleElement($page->loadDetails())) {
            return null;
        }

        $time = Date::floorToMinute();
        $pageId = (int) $page->id;

        $articles = ArticleModel::findBy(
            [
                "tl_article.pid = $pageId",
                "tl_article.published = '1'",
                "(tl_article.start = '' OR tl_article.start <= $time)",
                "(tl_article.stop = '' OR tl_article.stop > $time)",
            ],
            [],
            ['order' => 'tl_article.sorting'],
        );

        if (null === $articles) {
            return null;
        }

        foreach ($articles as $article) {
            // Publication alone is not enough: protected articles and elements are only
            // visible to members of the selected groups
            if (!Controller::isVisibleElement($article)) {
                continue;
            }

            if ($figure = $this->findContentFigure((int) $article->id, 'tl_article', $size)) {
                return $figure;
            }
        }

        return null;
    }

    /**
     * First image in the content elements of an article or of a nesting element
     * (slider, accordion, element group), in the order they are rendered.
     */
    private function findContentFigure(int $pid, string $table, array|int|string|null $size): Figure|null
    {
        foreach (ContentModel::findPublishedByPidAndTable($pid, $table) ?? [] as $element) {
            if (!Controller::isVisibleElement($element)) {
                continue;
            }

            if ($figure = $this->createElementFigure($element, $size)) {
                return $figure;
            }

            if ($this->compositor->supportsNesting(ContentElementReference::TAG_NAME.'.'.$element->type)
                && $figure = $this->findContentFigure((int) $element->id, 'tl_content', $size)
            ) {
                return $figure;
            }
        }

        return null;
    }

    private function createElementFigure(ContentModel $element, array|int|string|null $size): Figure|null
    {
        if ('gallery' === $element->type) {
            return $this->createGalleryFigure($element, $size);
        }

        // Image links have their own checkbox for the image
        $hasImage = match ($element->type) {
            'image' => true,
            'hyperlink' => (bool) $element->useImage,
            default => (bool) $element->addImage,
        };

        return $hasImage ? $this->createFigure($element->singleSRC, $size) : null;
    }

    /**
     * Same file list and order as the gallery element itself (folders included).
     */
    private function createGalleryFigure(ContentModel $element, array|int|string|null $size): Figure|null
    {
        try {
            $files = FilesystemUtil::listContentsFromSerialized($this->filesStorage, $element->multiSRC)
                ->filter(fn ($item) => \in_array($item->getExtension(true), $this->validExtensions, true))
            ;

            if ($sortMode = SortMode::tryFrom((string) $element->sortBy)) {
                $files = $files->sort($sortMode);
            }

            foreach ($files as $file) {
                $figure = $this->studio
                    ->createFigureBuilder()
                    ->fromStorage($this->filesStorage, $file->getPath())
                    ->setSize($size)
                    ->buildIfResourceExists()
                ;

                if ($figure) {
                    return $figure;
                }
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    private function createFigure(mixed $uuid, array|int|string|null $size): Figure|null
    {
        if (empty($uuid)) {
            return null;
        }

        if (Validator::isBinaryUuid($uuid)) {
            $uuid = StringUtil::binToUuid($uuid);
        }

        if (!\is_string($uuid) || !Validator::isStringUuid($uuid)) {
            return null;
        }

        try {
            return $this->studio
                ->createFigureBuilder()
                ->fromUuid($uuid)
                ->setSize($size)
                ->buildIfResourceExists()
            ;
        } catch (\Throwable) {
            return null;
        }
    }
}
