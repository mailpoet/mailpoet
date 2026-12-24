import { expect } from 'chai';
import NodeModule from 'module';

type Template = {
  slug: string;
  description: string;
  category: string;
  filters: { segmentType: string; action: string }[];
};

type TemplatesModule = {
  getTemplates: (isWooCommerceActive: boolean) => Template[];
  getTemplateCategories: (isWooCommerceActive: boolean) => { slug: string }[];
};

type ModuleLoader = (
  request: string,
  parent: unknown,
  isMain: boolean,
) => unknown;
type ModuleWithLoader = Record<string, ModuleLoader>;

const moduleLoadProperty = '_load';
const testRequire = (
  NodeModule as unknown as {
    createRequire: (path: string) => (path: string) => unknown;
  }
).createRequire(`${process.cwd()}/package.json`);

const wooCommerceSegmentTypes = [
  'woocommerce',
  'woocommerceMembership',
  'woocommerceSubscription',
];

const loadModule = (): TemplatesModule => {
  const moduleWithLoader = NodeModule as unknown as ModuleWithLoader;
  const originalModuleLoad = moduleWithLoader[moduleLoadProperty];
  // The templates only need the DateOperator enum, but its file is a React
  // component that loads the segments store and reads window globals.
  const mocks: Record<string, unknown> = {
    '../dynamic-segments-filters/fields/date-fields': {
      DateOperator: { IN_THE_LAST: 'inTheLast' },
    },
  };
  moduleWithLoader[moduleLoadProperty] = function load(
    request: string,
    parent: unknown,
    isMain: boolean,
  ) {
    return (
      mocks[request] ??
      originalModuleLoad.apply(this, [request, parent, isMain])
    );
  };
  try {
    return testRequire(
      './assets/js/src/segments/dynamic/templates/templates.tsx',
    ) as TemplatesModule;
  } finally {
    moduleWithLoader[moduleLoadProperty] = originalModuleLoad;
  }
};

describe('Segment templates', () => {
  let getTemplates: TemplatesModule['getTemplates'];
  let getTemplateCategories: TemplatesModule['getTemplateCategories'];

  before(() => {
    ({ getTemplates, getTemplateCategories } = loadModule());
  });

  describe('with WooCommerce', () => {
    it('lists the purchase categories and their templates', () => {
      const categories = getTemplateCategories(true).map(({ slug }) => slug);
      const slugs = getTemplates(true).map(({ slug }) => slug);

      expect(categories).to.deep.equal([
        'engagement',
        'purchase-history',
        'shopping-behavior',
      ]);
      expect(slugs).to.include.members(['first-time-buyers', 'big-spenders']);
    });

    it('keeps purchases in the engagement descriptions', () => {
      const engaged = getTemplates(true).find(
        ({ slug }) => slug === 'engaged-subscribers-30-days',
      );

      expect(engaged.description).to.include('purchase');
    });
  });

  describe('without WooCommerce', () => {
    it('lists only the engagement category', () => {
      const categories = getTemplateCategories(false).map(({ slug }) => slug);

      expect(categories).to.deep.equal(['engagement']);
    });

    it('lists every engagement template', () => {
      const slugs = getTemplates(false).map(({ slug }) => slug);

      expect(slugs).to.have.members([
        'recently-subscribed',
        'engaged-subscribers-30-days',
        'engaged-subscribers-3-months',
        'engaged-subscribers-6-months',
        'unengaged-subscribers',
        'clickers',
        'non-openers',
        'recent-clickers',
        'recent-openers',
      ]);
    });

    it('does not mention purchases in any description', () => {
      const withPurchase = getTemplates(false)
        .filter(({ description }) =>
          description.toLowerCase().includes('purchase'),
        )
        .map(({ slug }) => slug);

      expect(withPurchase).to.deep.equal([]);
    });

    // Templates are hidden by category, so this catches a template that needs
    // WooCommerce but was added to a category that stays visible.
    it('has no template with a filter that needs WooCommerce', () => {
      const needingWooCommerce = getTemplates(false)
        .filter(({ filters }) =>
          filters.some(
            ({ segmentType, action }) =>
              wooCommerceSegmentTypes.includes(segmentType) ||
              action === 'lastPurchaseDate',
          ),
        )
        .map(({ slug }) => slug);

      expect(needingWooCommerce).to.deep.equal([]);
    });
  });
});
