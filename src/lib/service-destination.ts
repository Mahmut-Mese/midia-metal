export interface ServiceDestination {
  slug: string;
  title: string;
}

export function resolveServiceSlug(value: string, services: ServiceDestination[]): string {
  const requested = value.trim();
  const desired = !requested || requested === 'Custom Metal Fabrication & Welding Services'
    ? 'custom-fabrication' : requested;
  return services.find(service => service.slug === desired)?.slug
    ?? services.find(service => service.title === desired)?.slug
    ?? '';
}
