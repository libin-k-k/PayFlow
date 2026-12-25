interface PageHeaderProps {
  title: string
  description: string
  kicker?: string
}

export function PageHeader({ title, description, kicker = 'Platform operations' }: PageHeaderProps) {
  return (
    <div className="pf-page-header">
      <p className="pf-page-kicker">{kicker}</p>
      <h1 className="pf-page-title">{title}</h1>
      <p className="pf-page-desc">{description}</p>
    </div>
  )
}
