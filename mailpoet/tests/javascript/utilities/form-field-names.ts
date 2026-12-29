import { JSDOM } from 'jsdom';

/**
 * In a browser, form.childNodes returns the fields named "childNodes" when the form has any.
 * jsdom does not do this, so this adds it for the given properties.
 */
export const exposeFormFieldsByName = (
  dom: JSDOM,
  properties: string[],
): void => {
  const prototype = dom.window.HTMLFormElement.prototype as HTMLFormElement;
  properties.forEach((property) => {
    Object.defineProperty(prototype, property, {
      configurable: true,
      get(this: HTMLFormElement): unknown {
        const fields = Array.from(this.elements).filter(
          (field) =>
            field.getAttribute('name') === property || field.id === property,
        );
        if (fields.length === 0) {
          return Reflect.get(
            Object.getPrototypeOf(prototype) as object,
            property,
            this,
          );
        }
        return fields.length === 1 ? fields[0] : fields;
      },
    });
  });
};
